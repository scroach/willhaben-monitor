<?php

declare(strict_types=1);

namespace App;

use App\Entity\Listing;
use App\Entity\ListingData;
use App\Entity\ListingSource;
use App\Entity\ListingType;
use App\Entity\ProxyAttempt;
use App\Entity\ProxyState;
use App\Enum\ProxyHealth;
use App\Enum\ProxyOutcome;
use App\Enum\ProxyTarget;
use App\Enum\ProxyTier;
use App\Message\DownloadImagesMessage;
use App\Proxy\Clock;
use App\Proxy\PremiumBudgetGuard;
use App\Proxy\PremiumImageTooLargeException;
use App\Proxy\PremiumProxySelector;
use App\Proxy\ProxyOutcomeClassifier;
use App\Proxy\ProxySelector;
use App\Proxy\ProxyStateUpdater;
use App\Proxy\RandomSource;
use App\Proxy\RetryBudget;
use App\Repository\ProxyAttemptRepository;
use App\Repository\ProxyStateRepository;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;

class WillhabenScraper
{
    private const SEARCH_MAX_ATTEMPTS = 5;
    private const SEARCH_MAX_SECONDS = 60;
    private const MAX_IMAGE_PROXY_ATTEMPTS = 3;
    private const NO_PROXY_COOLDOWN_SECONDS = 3600;
    private string $debugDir;
    private string $imageDir;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProxySelector $selector,
        private readonly ProxyStateUpdater $stateUpdater,
        private readonly ProxyOutcomeClassifier $classifier,
        private readonly ProxyStateRepository $proxyStates,
        private readonly ProxyAttemptRepository $proxyAttempts,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
        private readonly Clock $clock,
        private readonly RandomSource $random,
        private readonly PremiumProxySelector $premiumSelector,
        private readonly PremiumBudgetGuard $premiumBudget,
        Kernel $kernel,
    ) {
        $this->debugDir = $kernel->getProjectDir().'/var/debug/';
        $this->imageDir = $kernel->getProjectDir().'/public/willhaben_images/';
    }

    public function scrape(): void
    {
        $this->searchPages('https://www.willhaben.at/iad/immobilien/haus-kaufen/haus-angebote', ListingType::HOUSE);
        $this->searchPages('https://www.willhaben.at/iad/immobilien/grundstuecke/grundstueck-angebote', ListingType::LAND);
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
        // Search never falls back to a direct connection: only DB-backed HTTP proxies are eligible.
        $client = $this->createSearchClient();
        $startedAt = hrtime(true);
        $budget = new RetryBudget(self::SEARCH_MAX_ATTEMPTS, self::SEARCH_MAX_SECONDS);
        $triedHosts = [];
        $attempts = 0;

        while ($budget->canAttempt($attempts, $this->elapsedSeconds($startedAt))) {
            $now = $this->clock->now();
            $selected = $this->selector->select(
                $this->proxyStates->findFreeForRouting(),
                $triedHosts,
                $now,
                1,
            );

            if ($selected === []) {
                if ($attempts === 0) {
                    $premiumResult = $this->tryPremiumSearchProxy($url, $currentPage);
                    if ($premiumResult !== null) {
                        return $premiumResult;
                    }

                    throw new \RuntimeException(
                        'No eligible free proxy is available for willhaben search. Run `bin/console app:proxies:refresh` to populate the proxy pool.',
                    );
                }

                break;
            }

            $state = $selected[0];
            $proxyHost = (string) $state->getProxyUrl();
            $triedHosts[] = $proxyHost;
            $attempts++;
            $this->logger->info("using proxy: $proxyHost");

            $requestId = $now->getTimestamp();
            $started = hrtime(true);
            $status = null;
            $body = null;
            $error = null;
            $statsBytes = null;

            try {
                // https://www.willhaben.at/iad/immobilien/haus-kaufen/haus-angebote?0%5BareaId%5D=6&1%5BNO_OF_ROOMS_BUCKET%5D=4X4&2%5BNO_OF_ROOMS_BUCKET%5D=5X5&3%5BNO_OF_ROOMS_BUCKET%5D=6X9&4%5BESTATE_SIZE%2FLIVING_AREA_FROM%5D=95&5%5Brows%5D=200&6%5Bpage%5D=1
                // https://www.willhaben.at/iad/immobilien/haus-kaufen/haus-angebote?0%5BareaId%5D=6&1%5BNO_OF_ROOMS_BUCKET%5D=4X4&2%5BNO_OF_ROOMS_BUCKET%5D=5X5&3%5BNO_OF_ROOMS_BUCKET%5D=6X9&4%5BESTATE_SIZE/LIVING_AREA_FROM%5D=95&5%5Brows%5D=200&6%5Bpage%5D=1&sfId=60919f25-e533-4c18-80d9-6fcea1d01901&rows=30&isNavigation=true&areaId=6&page=1
                $query = $this->searchQuery($currentPage);

                $response = $client->get($url, [
                    'proxy' => $this->proxyOption($proxyHost),
                    'query' => $query,
                    'headers' => ['Accept-Encoding' => 'gzip'],
                    'http_errors' => false,
                    'on_stats' => function (TransferStats $stats) use (&$statsBytes): void {
                        $statsBytes = $this->bytesTransferred($stats);
                    },
                ]);

                $status = $response->getStatusCode();
                $body = (string) $response->getBody();
                $this->debugLog($requestId, $body, 'Response Success');
            } catch (GuzzleException $exception) {
                $error = $exception::class.': '.$exception->getMessage();
                $this->debugLog($requestId, $error, 'Request failed');
            }

            $result = null;
            $outcome = $this->classifier->classify($status, $error, $body, ProxyTarget::WILLHABEN_SEARCH);
            if ($outcome === ProxyOutcome::SUCCESS) {
                $result = $this->parseSearchResult($body ?? '');
                if ($result === null) {
                    $outcome = ProxyOutcome::TARGET_ERROR;
                }
            }

            $latencyMs = $this->elapsedMs($started);
            $this->recordProxyAttempt(
                $proxyHost,
                ProxyTarget::WILLHABEN_SEARCH,
                $outcome,
                $latencyMs,
                $statsBytes ?? ($body !== null ? strlen($body) : null),
                $now,
            );
            $this->stateUpdater->apply($state, $outcome, $now, (float) $latencyMs);
            $this->entityManager->flush();

            if ($result !== null) {
                return $result;
            }

            if ($outcome === ProxyOutcome::BLOCKED) {
                $this->logger->warning("proxy: $proxyHost is blocked by willhaben");
            } else {
                $this->logger->warning("proxy: $proxyHost failed with outcome {$outcome->value}");
            }
        }

        $premiumResult = $this->tryPremiumSearchProxy($url, $currentPage);
        if ($premiumResult !== null) {
            return $premiumResult;
        }

        throw new \RuntimeException(sprintf(
            'Could not fetch search results for %s page %d after %d proxy attempts.',
            $url,
            $currentPage,
            $attempts,
        ));
    }

    /**
     * One last-tier premium attempt after the free pool is exhausted. Never
     * updates ProxyState: premium rows have no health fields and stay outside
     * the free cooldown pool. Session stickiness across pages is a follow-up.
     */
    protected function tryPremiumSearchProxy(string $url, int $currentPage): ?ListingsResult
    {
        if (!$this->premiumSelector->isEnabled()) {
            return null;
        }

        $proxy = $this->premiumSelector->select();
        if ($proxy === null) {
            return null;
        }

        $now = $this->clock->now();
        if (!$this->premiumBudget->canSpend(ProxyTarget::WILLHABEN_SEARCH)) {
            return null;
        }

        $hostPort = (string) $proxy->getHostPort();
        try {
            $proxyOption = $this->premiumSelector->buildProxyOption($proxy);
        } catch (\RuntimeException) {
            $this->logger->error('Premium search proxy credentials could not be decrypted for '.$hostPort);

            return null;
        }

        $client = $this->createSearchClient();
        $started = hrtime(true);
        $status = null;
        $body = null;
        $error = null;
        $statsBytes = null;

        try {
            $response = $client->get($url, [
                'proxy' => $proxyOption,
                'query' => $this->searchQuery($currentPage),
                'headers' => ['Accept-Encoding' => 'gzip'],
                'http_errors' => false,
                'on_stats' => function (TransferStats $stats) use (&$statsBytes): void {
                    $statsBytes = $this->bytesTransferred($stats);
                },
            ]);

            $status = $response->getStatusCode();
            $body = (string) $response->getBody();
            $this->debugLog($now->getTimestamp(), $body, 'Premium response');
        } catch (GuzzleException $exception) {
            $error = $this->sanitizePremiumError($exception, $proxyOption);
            $this->logger->warning('Premium proxy '.$hostPort.' search request failed: '.$error);
            $this->debugLog($now->getTimestamp(), $error, 'Premium request failed');
        }

        $result = null;
        $outcome = $this->classifier->classify($status, $error, $body, ProxyTarget::WILLHABEN_SEARCH);
        if ($outcome === ProxyOutcome::SUCCESS) {
            $result = $this->parseSearchResult($body ?? '');
            if ($result === null) {
                $outcome = ProxyOutcome::TARGET_ERROR;
            }
        }

        $latencyMs = $this->elapsedMs($started);
        $bytes = $statsBytes ?? ($body !== null ? strlen($body) : null);
        $this->recordProxyAttempt(
            $hostPort,
            ProxyTarget::WILLHABEN_SEARCH,
            $outcome,
            $latencyMs,
            $bytes,
            $now,
        );
        $this->premiumBudget->recordUsage(ProxyTarget::WILLHABEN_SEARCH, (int) ($bytes ?? 0), $hostPort, $now);
        $this->entityManager->flush();

        if ($result !== null) {
            $this->logger->info('using premium proxy: '.$hostPort);

            return $result;
        }

        $this->logger->warning('premium proxy: '.$hostPort.' failed with outcome '.$outcome->value);

        return null;
    }

    private function searchQuery(int $currentPage): string
    {
        return \GuzzleHttp\Psr7\Query::build([
            'areaId' => 6,
            'rows' => 200,
            'page' => $currentPage,
        ]);
    }

    private function parseSearchResult(string $body): ?ListingsResult
    {
        $marker = '<script id="__NEXT_DATA__" type="application/json">';
        if (!str_contains($body, $marker)) {
            return null;
        }

        $json = explode($marker, $body, 2)[1];
        if (!str_contains($json, '</script>')) {
            return null;
        }

        $json = explode('</script>', $json, 2)[0];
        $data = json_decode($json, true);
        if (!is_array($data) || !is_array($data['props']['pageProps']['searchResult'] ?? null)) {
            return null;
        }

        return ListingsResult::fromJson($data);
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

            $now = $this->clock->now();
            if ($this->isDirectAllowed($now)) {
                try {
                    $this->downloadImage($this->setupClient(['proxy' => '']), $remoteUrl, $localPath);
                    $downloaded = true;
                    $this->logger->info('Downloaded image '.$imageUrl.' via direct connection');
                } catch (\RuntimeException $exception) {
                    $status = $exception instanceof ResponseException
                        ? $exception->getResponse()->getStatusCode()
                        : null;
                    $reason = $status === 403
                        ? 'willhaben returned HTTP 403'
                        : $exception->getMessage();
                    $this->recordDirectFailure($exception, $now);
                    $this->logger->warning('Direct image download failed; falling back to proxies: '.$reason);
                }
            } else {
                $directState = $this->proxyStates->findDirectState();
                $this->logger->info(sprintf(
                    'Skipping direct image download during no-proxy cooldown until %s',
                    $directState?->getCooldownUntil()?->format(DATE_ATOM) ?? 'unknown',
                ));
            }

            if (!$downloaded) {
                $triedHosts = [];
                for ($attempt = 0; $attempt < self::MAX_IMAGE_PROXY_ATTEMPTS; $attempt++) {
                    $now = $this->clock->now();
                    $selected = $this->selector->select(
                        $this->proxyStates->findFreeForRouting(),
                        $triedHosts,
                        $now,
                        1,
                    );

                    if ($selected === []) {
                        $this->logger->error('No eligible free proxy available for image '.$imageUrl);
                        break;
                    }

                    $state = $selected[0];
                    $proxyHost = (string) $state->getProxyUrl();
                    $triedHosts[] = $proxyHost;

                    $started = hrtime(true);
                    $status = null;
                    $body = null;
                    $statsBytes = null;

                    try {
                        $this->downloadImage(
                            $this->setupClient(['proxy' => $this->proxyOption($proxyHost)]),
                            $remoteUrl,
                            $localPath,
                            [
                                'on_stats' => function (TransferStats $stats) use (&$statsBytes): void {
                                    $statsBytes = $this->bytesTransferred($stats);
                                },
                            ],
                        );
                        $downloaded = true;
                        $outcome = ProxyOutcome::SUCCESS;
                        $this->logger->info('Downloaded image '.$imageUrl.' via proxy '.$proxyHost);
                    } catch (\RuntimeException $exception) {
                        $response = $exception instanceof ResponseException ? $exception->getResponse() : null;
                        if ($response !== null) {
                            $status = $response->getStatusCode();
                            $body = (string) $response->getBody();
                        }
                        $outcome = $this->classifyDownloadFailure($exception, $status, $body);
                        $this->logger->error('Download of image via proxy '.$proxyHost.' failed: '.$exception->getMessage());
                    }

                    $latencyMs = $this->elapsedMs($started);
                    $this->recordProxyAttempt(
                        $proxyHost,
                        ProxyTarget::WILLHABEN_IMAGE,
                        $outcome,
                        $latencyMs,
                        $statsBytes ?? ($body !== null ? strlen($body) : null),
                        $now,
                    );
                    $this->stateUpdater->apply($state, $outcome, $now, (float) $latencyMs);
                    $this->entityManager->flush();

                    if ($downloaded) {
                        break;
                    }
                }
            }

            if (!$downloaded) {
                $downloaded = $this->tryPremiumImageProxy($remoteUrl, $localPath);
                if ($downloaded) {
                    $this->logger->info('Downloaded image '.$imageUrl.' via premium proxy');
                }
            }

            if ($downloaded) {
                $downloadedSomething = true;
            } else {
                $this->logger->error('Could not download image '.$imageUrl.' after all attempts');
            }
        }

        if ($downloadedSomething) {
            $this->pause(10 + (int) floor($this->random->nextFloat() * 21));
        }
    }

    /**
     * One last-tier premium attempt for an image after direct and free proxies
     * fail. Content-Length is checked in on_headers before the body downloads;
     * ProxyState is never updated for premium rows.
     */
    protected function tryPremiumImageProxy(string $remoteUrl, string $localPath): bool
    {
        if (!$this->premiumSelector->isEnabled()) {
            return false;
        }

        $proxy = $this->premiumSelector->select();
        if ($proxy === null) {
            return false;
        }

        $now = $this->clock->now();
        if (!$this->premiumBudget->canSpend(ProxyTarget::WILLHABEN_IMAGE)) {
            return false;
        }

        $hostPort = (string) $proxy->getHostPort();
        try {
            $proxyOption = $this->premiumSelector->buildProxyOption($proxy);
        } catch (\RuntimeException) {
            $this->logger->error('Premium image proxy credentials could not be decrypted for '.$hostPort);

            return false;
        }

        $remainingShare = $this->premiumBudget->remainingShareBytes(ProxyTarget::WILLHABEN_IMAGE);
        $started = hrtime(true);
        $downloaded = false;
        $status = null;
        $body = null;
        $statsBytes = null;
        $outcome = ProxyOutcome::TARGET_ERROR;

        try {
            $this->downloadImage(
                $this->setupClient(['proxy' => $proxyOption]),
                $remoteUrl,
                $localPath,
                [
                    'on_stats' => function (TransferStats $stats) use (&$statsBytes): void {
                        $statsBytes = $this->bytesTransferred($stats);
                    },
                    'on_headers' => function (ResponseInterface $response) use ($remainingShare): void {
                        $header = trim($response->getHeaderLine('Content-Length'));
                        if ($header !== '' && ctype_digit($header) && (int) $header > $remainingShare) {
                            throw new PremiumImageTooLargeException((int) $header, $remainingShare);
                        }
                    },
                ],
            );
            $downloaded = true;
            $outcome = ProxyOutcome::SUCCESS;
            $this->logger->info('Downloaded image via premium proxy '.$hostPort);
        } catch (\RuntimeException $exception) {
            $response = $exception instanceof ResponseException ? $exception->getResponse() : null;
            if ($response !== null) {
                $status = $response->getStatusCode();
                $body = (string) $response->getBody();
            }

            $previous = $exception->getPrevious();
            if ($previous instanceof PremiumImageTooLargeException) {
                $this->logger->warning(sprintf(
                    'Skipping premium image download via %s: Content-Length %d exceeds remaining image share %d.',
                    $hostPort,
                    $previous->contentLength,
                    $previous->remainingBytes,
                ));
            } else {
                $outcome = $this->classifyDownloadFailure($exception, $status, $body);
                $this->logger->error(
                    'Premium proxy '.$hostPort.' image download failed: '.$this->sanitizePremiumError($exception, $proxyOption),
                );
            }
        }

        $latencyMs = $this->elapsedMs($started);
        $bytes = $statsBytes ?? ($body !== null ? strlen($body) : null);
        $this->recordProxyAttempt(
            $hostPort,
            ProxyTarget::WILLHABEN_IMAGE,
            $outcome,
            $latencyMs,
            $bytes,
            $now,
        );
        $this->premiumBudget->recordUsage(ProxyTarget::WILLHABEN_IMAGE, (int) ($bytes ?? 0), $hostPort, $now);
        $this->entityManager->flush();

        return $downloaded;
    }

    protected function pause(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * @param array<string, mixed> $requestOptions
     */
    private function downloadImage(Client $client, string $remoteUrl, string $localPath, array $requestOptions = []): void
    {
        $response = $client->get($remoteUrl, [
            'headers' => ['Accept-Encoding' => 'gzip'],
            ...$requestOptions,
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

    private function classifyDownloadFailure(\RuntimeException $exception, ?int $status, ?string $body): ProxyOutcome
    {
        if ($status !== null) {
            return $this->classifier->classify($status, $exception->getMessage(), $body, ProxyTarget::WILLHABEN_IMAGE);
        }

        if (str_starts_with($exception->getMessage(), 'Unexpected image response')) {
            return ProxyOutcome::TARGET_ERROR;
        }

        return $this->classifier->classify(
            null,
            $exception::class.': '.$exception->getMessage(),
            null,
            ProxyTarget::WILLHABEN_IMAGE,
        );
    }

    private function isDirectAllowed(\DateTimeImmutable $now): bool
    {
        $state = $this->proxyStates->findDirectState();
        if ($state === null) {
            return true;
        }

        if ($state->getState() === ProxyHealth::DEAD) {
            return false;
        }

        if ($state->getState() === ProxyHealth::COOLING) {
            $cooldownUntil = $state->getCooldownUntil();

            return $cooldownUntil === null || $cooldownUntil <= $now;
        }

        return true;
    }

    private function recordDirectFailure(\RuntimeException $exception, \DateTimeImmutable $now): void
    {
        $response = $exception instanceof ResponseException ? $exception->getResponse() : null;
        $status = $response?->getStatusCode();
        $body = $response !== null ? (string) $response->getBody() : null;
        $outcome = $this->classifyDownloadFailure($exception, $status, $body);

        $state = $this->proxyStates->findDirectState();
        if ($state === null) {
            $state = (new ProxyState())
                ->setProxyUrl(ProxyState::DIRECT_KEY)
                ->setTier(ProxyTier::FREE)
                ->setSource(ProxyState::DIRECT_SOURCE);
            $this->proxyStates->save($state);
        }

        $state->setState(ProxyHealth::COOLING)
            ->setFailCount($state->getFailCount() + 1)
            ->setConsecutiveFailures($state->getConsecutiveFailures() + 1)
            ->setCooldownUntil($now->modify(sprintf('+%d seconds', self::NO_PROXY_COOLDOWN_SECONDS)))
            ->setLastUsedAt($now);

        if ($outcome === ProxyOutcome::BLOCKED) {
            $state->setBlockCount($state->getBlockCount() + 1);
        }

        $this->logger->warning(sprintf(
            'Disabling direct (no-proxy) image downloads for %d seconds until %s',
            self::NO_PROXY_COOLDOWN_SECONDS,
            $state->getCooldownUntil()?->format(DATE_ATOM) ?? 'unknown',
        ));

        $this->entityManager->flush();
    }

    private function recordProxyAttempt(
        string $proxyHost,
        ProxyTarget $target,
        ProxyOutcome $outcome,
        ?int $latencyMs,
        ?int $bytes,
        \DateTimeImmutable $now,
    ): void {
        $attempt = (new ProxyAttempt())
            ->setProxyHost($proxyHost)
            ->setTarget($target)
            ->setOutcome($outcome)
            ->setLatencyMs($latencyMs)
            ->setBytes($bytes)
            ->setCreatedAt($now);
        $this->proxyAttempts->save($attempt);
    }

    private function bytesTransferred(TransferStats $stats): int
    {
        $handlerStats = $stats->getHandlerStats();

        if (array_key_exists('size_download', $handlerStats)) {
            $download = (int) $handlerStats['size_download'];
        } else {
            $response = $stats->getResponse();
            $download = $response !== null ? (int) ($response->getBody()->getSize() ?? 0) : 0;
        }

        if (array_key_exists('size_upload', $handlerStats)) {
            $upload = (int) $handlerStats['size_upload'];
        } else {
            $upload = (int) ($stats->getRequest()->getBody()->getSize() ?? 0);
        }

        return max(0, $download + $upload);
    }

    /**
     * Strips decrypted proxy URLs/credentials before the error reaches logs or
     * debug files, while keeping the exception class/cURL text needed by the classifier.
     */
    private function sanitizePremiumError(\Throwable $exception, string $proxyOption): string
    {
        $message = $exception::class.': '.$exception->getMessage();
        $message = str_replace($proxyOption, '[premium-proxy]', $message);

        $parts = parse_url($proxyOption);
        if (is_array($parts)) {
            $user = isset($parts['user']) ? rawurldecode((string) $parts['user']) : '';
            $pass = isset($parts['pass']) ? rawurldecode((string) $parts['pass']) : '';
            if ($user !== '' && $pass !== '') {
                $message = str_replace($user.':'.$pass, '[redacted]', $message);
            }
            if ($user !== '') {
                $message = str_replace($user.'@', '[redacted]@', $message);
            }
            if (strlen($pass) >= 3) {
                $message = str_replace($pass, '[redacted]', $message);
            }
        }

        return preg_replace('#//[^/@\s]+@#', '//[redacted]@', $message) ?? $message;
    }

    private function proxyOption(string $proxyHost): string
    {
        if (str_starts_with($proxyHost, 'http://') || str_starts_with($proxyHost, 'https://')) {
            return $proxyHost;
        }

        return 'http://'.$proxyHost;
    }

    private function elapsedMs(int $startedNs): int
    {
        return (int) round((hrtime(true) - $startedNs) / 1_000_000);
    }

    private function elapsedSeconds(int $startedNs): float
    {
        return (hrtime(true) - $startedNs) / 1e9;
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

    protected function setupClient(array $customOptions = []): Client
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
