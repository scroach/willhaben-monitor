<?php

declare(strict_types=1);

namespace App;

use App\Entity\Listing;
use App\Entity\ListingData;
use App\Entity\ListingSource;
use App\Entity\ListingType;
use App\Message\DownloadImagesMessage;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;

class WillhabenScraper
{
    private const MAX_RETRIES = 3;
    private const MAX_RETRIES_PER_PROXY = 3;
    private const MAX_IMAGE_PROXY_ATTEMPTS = 3;
    private const NO_PROXY_COOLDOWN_SECONDS = 3600;
    private string $debugDir;
    private string $imageDir;
    private int $noProxyDisabledUntil = 0;
    private string $noProxyCooldownFile;
    private string $proxyStatsFile;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private array $proxies,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        Kernel $kernel,
    ) {
        $this->debugDir = $kernel->getProjectDir().'/var/debug/';
        $this->imageDir = $kernel->getProjectDir().'/public/willhaben_images/';
        $this->noProxyCooldownFile = $kernel->getProjectDir().'/var/image_no_proxy_cooldown.txt';
        $this->proxyStatsFile = $kernel->getProjectDir().'/var/proxies_stats.txt';
    }

    public function scrape(): void
    {
        $this->searchPages('https://www.willhaben.at/iad/immobilien/haus-kaufen/haus-angebote', ListingType::HOUSE);
        $this->searchPages('https://www.willhaben.at/iad/immobilien/grundstuecke/grundstueck-angebote', ListingType::LAND);
    }

    private function fetchRandomProxy(): string
    {
        if (!$this->proxies) {
            $this->logger->notice("no proxies left... fetching new ones...");
            $this->proxies = $this->fetchProxies();
        }

        if (!$this->proxies) {
            throw new \RuntimeException('No proxies available: the proxy list is still empty after refetching.');
        }

        return $this->proxies[array_rand($this->proxies)];
    }

    protected function fetchProxies(): array
    {
        $client = new Client([]);

        $proxis = $client->get('https://spys.me/proxy.txt');
        $contents = $proxis->getBody()->getContents();

        // fetch all proxies that have the Anonymous or High Anonymous flag

        preg_match_all('/([\d.:]+) \w{2}-[AH]!?/', $contents, $matches);

        $this->logger->notice("got ".count($matches[1])." proxies");

        return $matches[1];
    }

    private function blacklistProxy(string $proxy): void
    {
        unset($this->proxies[array_search($proxy, $this->proxies, true)]);
        $this->logger->info("banned proxy, got ".count($this->proxies)." left");
        $this->logProxy($proxy, false);
    }

    private function logProxy(string $proxy, bool $isGood): void
    {
        try {
            $filesystem = new Filesystem();
            if (!$filesystem->exists($this->proxyStatsFile)) {
                $filesystem->mkdir(\dirname($this->proxyStatsFile));
                touch($this->proxyStatsFile);
                chmod($this->proxyStatsFile, 0664);
            }
            $proxyStats = json_decode(file_get_contents($this->proxyStatsFile), true);
            $proxyStats = $proxyStats ?: [];
            $proxyStats[$proxy] ??= ['good' => 0, 'bad' => 0];
            $proxyStats[$proxy][$isGood ? 'good' : 'bad']++;

            file_put_contents($this->proxyStatsFile, json_encode($proxyStats, JSON_PRETTY_PRINT));
        } catch (\Throwable $e) {
            $this->logger->error($e->getMessage());
        }
    }

    private function searchPages(string $url, ListingType $type): void
    {
        $currentPage = 1;

        do {
            $this->entityManager->clear();
            $listings = [];
            $processedNewData = [];
            $listingsResult = $this->doSearchRequest($url, $currentPage);
            $count = count($listingsResult->getListings());

            $this->logger->info("got search response, found $count listings on page {$listingsResult->getCurrentPage()} of {$listingsResult->getMaxPage()}");

            foreach ($listingsResult->getListings() as $listing) {
                $listing->setType($type);
                $newListingData = $listing->getListingData()->first();
                $this->entityManager->persist($newListingData);
                $processedNewData[] = $newListingData;

                $existing = $this->entityManager->getRepository(Listing::class)->findOneBy([
                    'willhabenId' => $listing->getWillhabenId(),
                    'source' => ListingSource::WILLHABEN->value,
                ]);
                if ($existing) {
                    $existing->addListingData($newListingData);
                    $existing->setLastSeen(new \DateTimeImmutable());
                    $listings[] = $existing;
                } else {
                    $listings[] = $listing;
                    $this->entityManager->persist($listing);
                }
            }
            $this->entityManager->flush();

            foreach ($processedNewData as $listingData) {
                if ($this->hasMissingImages($listingData)) {
                    $this->bus->dispatch(new DownloadImagesMessage($listingData->getListing()->getId()));
                }
            }

            $maxPage = $listingsResult->getMaxPage();
            $currentPage++;
        } while ($currentPage <= $maxPage);

        $this->logger->info("done!");
    }

    function doSearchRequest(string $url, int $currentPage): ListingsResult
    {
        $client = $this->createSearchClient();

        $requestId = time();
        $requestRetry = 0;
        do {
            $requestRetry++;
            $proxyRetry = 0;
            $randomProxy = $this->fetchRandomProxy();
            $this->logger->info("using proxy: $randomProxy");
            do {
                try {
                    // https://www.willhaben.at/iad/immobilien/haus-kaufen/haus-angebote?0%5BareaId%5D=6&1%5BNO_OF_ROOMS_BUCKET%5D=4X4&2%5BNO_OF_ROOMS_BUCKET%5D=5X5&3%5BNO_OF_ROOMS_BUCKET%5D=6X9&4%5BESTATE_SIZE%2FLIVING_AREA_FROM%5D=95&5%5Brows%5D=200&6%5Bpage%5D=1
                    // https://www.willhaben.at/iad/immobilien/haus-kaufen/haus-angebote?0%5BareaId%5D=6&1%5BNO_OF_ROOMS_BUCKET%5D=4X4&2%5BNO_OF_ROOMS_BUCKET%5D=5X5&3%5BNO_OF_ROOMS_BUCKET%5D=6X9&4%5BESTATE_SIZE/LIVING_AREA_FROM%5D=95&5%5Brows%5D=200&6%5Bpage%5D=1&sfId=60919f25-e533-4c18-80d9-6fcea1d01901&rows=30&isNavigation=true&areaId=6&page=1
                    $params = [
                        'areaId' => 6,
                        'rows' => 200,
                        'page' => $currentPage,
                    ];

                    $query = \GuzzleHttp\Psr7\Query::build($params);

                    $response = $client->get($url, [
                        'proxy' => $randomProxy,
                        'query' => $query,
                        'headers' => ['Accept-Encoding' => 'gzip'],
                    ]);

                    $this->debugLog($requestId, (string)$response->getBody(), 'Response Success');
                    $this->logProxy($randomProxy, true);

                    $result = (string)$response->getBody();
                    $result = explode('<script id="__NEXT_DATA__" type="application/json">', $result)[1];
                    $result = explode('</script>', $result)[0];
                    $result = json_decode($result, true);

                    return ListingsResult::fromJson($result);
                } catch (ConnectException $exception) {
                    $this->debugLog($requestId, $exception->getMessage(), 'Request failed');
                    $this->logger->error("request failed, retrying in 10... ".$exception->getMessage());
                    $proxyRetry++;
                    sleep(10);
                } catch (RequestException $exception) {
                    $failedBody = (string) $exception->getResponse()?->getBody();
                    $this->debugLog($requestId, $exception->getMessage(), 'Request failed');
                    $this->debugLog($requestId, $failedBody, 'Response Body');
                    $this->debugLog($requestId, json_encode($exception->getResponse()?->getHeaders() ?? [], JSON_PRETTY_PRINT), 'Response Body');

                    if (str_contains($failedBody, 'IP address is blocked') || str_contains($failedBody, 'IP-Adresse wurde blockiert')) {
                        $this->logger->warning("IP / proxy is blocked by willhaben, no need to retry...");
                        $proxyRetry = self::MAX_RETRIES_PER_PROXY;
                    } else {
                        $this->logger->error("request failed, retrying in 10... ".$exception->getMessage());
                        $proxyRetry++;
                        sleep(10);
                    }
                } catch (GuzzleException $exception) {
                    $this->debugLog($requestId, $exception->getMessage(), 'Request failed');
                    $this->logger->error("request failed, retrying in 10... ".$exception->getMessage());
                    $proxyRetry++;
                    sleep(10);
                }
            } while ($proxyRetry < self::MAX_RETRIES_PER_PROXY);

            $this->blacklistProxy($randomProxy);
            $this->logger->warning("proxy: $randomProxy is no good :(");
        } while ($requestRetry < self::MAX_RETRIES);

        throw new \RuntimeException(sprintf(
            'Could not fetch search results for %s page %d after %d proxy attempts.',
            $url,
            $currentPage,
            self::MAX_RETRIES,
        ));
    }

    protected function createSearchClient(): Client
    {
        return new Client([
            'timeout' => 30,
            'verify' => true,
        ]);
    }

    public function fetchImage(Listing $listing)
    {
        $this->logger->info('Started fetching listing images', ['listingId' => $listing->getId()]);

        $imageUrls = $listing->getCurrentListingData()->getImages();
        $imageBaseUrl = 'https://cache.willhaben.at/mmo/';

        $downloadedSomething = false;
        $filesystem = new Filesystem();

        foreach ($imageUrls as $i => $imageUrl) {
            $localPath = $this->imageDir.$imageUrl;
            $remoteUrl = $imageBaseUrl.$imageUrl;

            if ($filesystem->exists($localPath)) {
                $this->logger->info('Skipping existing image '.$imageUrl);
                continue;
            }

            $this->logger->info('Downloading image '.$imageUrl.' ('.($i+1).'/'.count($imageUrls).')');
            $downloaded = false;

            $noProxyDisabledUntil = $this->getNoProxyDisabledUntil();
            if (time() < $noProxyDisabledUntil) {
                $this->logger->info(sprintf(
                    'Skipping direct image download during no-proxy cooldown until %s',
                    date(DATE_ATOM, $noProxyDisabledUntil),
                ));
            } else {
                try {
                    $this->downloadImage($this->setupClient(['proxy' => '']), $remoteUrl, $localPath);
                    $downloaded = true;
                    $this->logger->info('Downloaded image '.$imageUrl.' via direct connection');
                } catch (\RuntimeException $exception) {
                    $status = $exception instanceof RequestException
                        ? $exception->getResponse()?->getStatusCode()
                        : null;
                    $reason = $status === 403
                        ? 'willhaben returned HTTP 403'
                        : $exception->getMessage();
                    $this->disableNoProxy($reason);
                    $this->logger->warning('Direct image download failed; falling back to proxies: '.$exception->getMessage());
                }
            }

            if (!$downloaded) {
                $proxyAttempts = $this->pickImageProxies(self::MAX_IMAGE_PROXY_ATTEMPTS);
                if (!$proxyAttempts) {
                    $this->logger->error('No proxy available for image '.$imageUrl);
                }

                foreach ($proxyAttempts as $proxy) {
                    try {
                        $this->downloadImage($this->setupClient(['proxy' => $proxy]), $remoteUrl, $localPath);
                        $downloaded = true;
                        $this->logger->info('Downloaded image '.$imageUrl.' via proxy '.$proxy);
                        $this->logProxy($proxy, true);
                        break;
                    } catch (\RuntimeException $exception) {
                        $this->logger->error('Download of image via proxy '.$proxy.' failed: '.$exception->getMessage());
                        $this->logProxy($proxy, false);
                    }
                }
            }

            if ($downloaded) {
                $downloadedSomething = true;
            } else {
                $this->logger->error('Could not download image '.$imageUrl.' after all attempts');
            }
        }

        if ($downloadedSomething) {
            sleep(rand(10, 30));
        }
    }

    private function downloadImage(Client $client, string $remoteUrl, string $localPath): void
    {
        $response = $client->get($remoteUrl, [
            'headers' => ['Accept-Encoding' => 'gzip'],
        ]);

        $contentType = strtolower($response->getHeaderLine('Content-Type'));
        if (!str_starts_with($contentType, 'image/')) {
            throw new \RuntimeException(sprintf(
                'Unexpected image response: HTTP %d, content-type "%s"',
                $response->getStatusCode(),
                $contentType,
            ));
        }

        (new Filesystem())->appendToFile($localPath, $response->getBody()->getContents());
    }

    private function getNoProxyDisabledUntil(): int
    {
        $until = $this->noProxyDisabledUntil;
        $filesystem = new Filesystem();

        if ($filesystem->exists($this->noProxyCooldownFile)) {
            try {
                $storedUntil = (int) trim($filesystem->readFile($this->noProxyCooldownFile));
                $until = max($until, $storedUntil);
            } catch (IOException $exception) {
                $this->logger->error('Could not read no-proxy image cooldown: '.$exception->getMessage());
            }
        }

        return $until;
    }

    private function disableNoProxy(string $reason): void
    {
        $until = time() + self::NO_PROXY_COOLDOWN_SECONDS;
        $this->noProxyDisabledUntil = $until;

        try {
            (new Filesystem())->dumpFile($this->noProxyCooldownFile, (string) $until);
        } catch (IOException $exception) {
            $this->logger->error('Could not persist no-proxy image cooldown to '.$this->noProxyCooldownFile.': '.$exception->getMessage());
        }

        $this->logger->warning(sprintf(
            'Disabling direct (no-proxy) image downloads for %d seconds until %s: %s',
            self::NO_PROXY_COOLDOWN_SECONDS,
            date(DATE_ATOM, $until),
            $reason,
        ));
    }

    /**
     * @return string[]
     */
    private function pickImageProxies(int $limit): array
    {
        if (!$this->proxies) {
            try {
                $this->fetchRandomProxy();
            } catch (\RuntimeException|\ValueError $exception) {
                $this->logger->error('Could not fetch proxies for image download: '.$exception->getMessage());
                return [];
            }
        }

        $proxies = array_values(array_unique($this->proxies));
        shuffle($proxies);

        return array_slice($proxies, 0, $limit);
    }

    private function hasMissingImages(ListingData $listingData): bool
    {
        $imageUrls = $listingData->getImages();

        $filesystem = new Filesystem();
        foreach ($imageUrls as $imageUrl) {
            $localPath = $this->imageDir.$imageUrl;

            if (!$filesystem->exists($localPath)) {
                return true;
            }
        }
        return false;
    }

    private function debugLog(int $requestId, string $content, string $header = ''): void
    {
        $filesystem = new Filesystem();
        $logFile = $this->debugDir.'request_'.$requestId.'.log';

        if ($header) {
            $filesystem->appendToFile($logFile, "###############################################\r\n");
            $filesystem->appendToFile($logFile, $header."\r\n");
            $filesystem->appendToFile($logFile, "###############################################\r\n");
        }
        $filesystem->appendToFile($logFile, $content."\r\n");
    }

    private function setupClient(array $customOptions = []): Client
    {
        return new Client([
            // Follow redirects automatically (like a browser)
            'allow_redirects' => [
                'max'             => 10,
                'strict'          => false,
                'referer'         => true, // Send Referer on redirects
                'protocols'       => ['http', 'https'],
                'track_redirects' => true
            ],
            // Enable cookies
            'cookies' => new CookieJar(),
            // Timeouts mimicking user patience
            'timeout'         => 15.0,
            'connect_timeout' => 5.0,
            // Enable HTTP decompression (Brotli, Gzip, Deflate)
            'decode_content' => true,
            // HTTP/2 support (browsers default to HTTP/2 where available)
            'version' => 2.0,
            // Comprehensive Browser-like Headers
            'headers' => [
                // Realistic Chrome User-Agent string
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                // Standard Chrome Accept header
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
                // Language preferences
                'Accept-Language' => 'en-US,en;q=0.9',
                // Browser compression support
                'Accept-Encoding' => 'gzip, deflate, br, zstd',
                // Sec-Fetch headers (Crucial for bypassing modern Cloudflare/Akamai checks)
                'Sec-Fetch-Dest' => 'document',
                'Sec-Fetch-Mode' => 'navigate',
                'Sec-Fetch-Site' => 'none',
                'Sec-Fetch-User' => '?1',
                // Client Hints (Sec-CH-UA)
                'Sec-CH-UA' => '"Not-A.Brand";v="99", "Chromium";v="124", "Google Chrome";v="124"',
                'Sec-CH-UA-Mobile' => '?0',
                'Sec-CH-UA-Platform' => '"Windows"',
                // Connection & Cache controls
                'Upgrade-Insecure-Requests' => '1',
                'Cache-Control'             => 'max-age=0',
            ],
            ...$customOptions,
        ]);
    }

}
