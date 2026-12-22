<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

use App\Enum\ProxyOutcome;
use App\Enum\ProxyTarget;
use App\Proxy\ProxyOutcomeClassifier;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Pool;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

final class WillhabenProxyVerifier
{
    public const SEARCH_URL = 'https://www.willhaben.at/iad/immobilien/haus-kaufen/haus-angebote?areaId=6&rows=200&page=1';
    public const IMAGE_BASE = 'https://cache.willhaben.at/mmo/';
    public const CONNECT_TIMEOUT = 8.0;
    public const READ_TIMEOUT = 25.0;

    private const REQUEST_TIMEOUT = self::CONNECT_TIMEOUT + self::READ_TIMEOUT;

    private const BROWSER_HEADERS = [
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
        'Accept-Language' => 'de-AT,de;q=0.9,en;q=0.8',
        'Sec-Fetch-Dest' => 'document',
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-Site' => 'none',
        'Sec-Fetch-User' => '?1',
        'Sec-CH-UA' => '"Not-A.Brand";v="99", "Chromium";v="124", "Google Chrome";v="124"',
        'Sec-CH-UA-Mobile' => '?0',
        'Sec-CH-UA-Platform' => '"Windows"',
        'Upgrade-Insecure-Requests' => '1',
    ];

    private const BLOCK_MARKERS = [
        'IP address is blocked',
        'IP-Adresse wurde blockiert',
        'Just a moment...',
        'cf-chl-',
    ];

    private const NEXT_DATA_RE = '/<script[^>]*id=["\']__NEXT_DATA__["\'][^>]*>(.*?)<\/script>/is';
    private const DIRECT_IMAGE_RE = '#https?://cache\.willhaben\.at/mmo/([^"\\\\\s<]+)#';
    private const ATTR_IMAGE_RE = '/"name"\s*:\s*"ALL_IMAGE_URLS".*?"values"\s*:\s*\[\s*"([^"]+)"/s';

    public function __construct(
        private readonly ClientInterface $client,
        private readonly ProxyOutcomeClassifier $classifier,
    ) {
    }

    public function verifyOne(string $proxyHost): ProxyVerifyResult
    {
        return $this->verifyPromise($proxyHost)->wait();
    }

    /**
     * @param list<string>                          $proxyHosts
     * @param callable(ProxyVerifyResult):void|null $onResult
     *
     * @return array<string, ProxyVerifyResult>
     */
    public function verifyBatch(
        array $proxyHosts,
        int $workers = 4,
        int $maxSeconds = 300,
        ?callable $onResult = null,
    ): array {
        $results = [];
        if ($proxyHosts === []) {
            return $results;
        }

        $started = hrtime(true);
        $requests = (function () use ($proxyHosts, $maxSeconds, $started): \Generator {
            foreach ($proxyHosts as $proxyHost) {
                if ($maxSeconds > 0 && (hrtime(true) - $started) / 1e9 >= $maxSeconds) {
                    break;
                }

                yield $proxyHost => fn (array $options = []): PromiseInterface => $this->verifyPromise($proxyHost);
            }
        })();

        $pool = new Pool($this->client, $requests, [
            'concurrency' => max(1, $workers),
            'fulfilled' => static function (ProxyVerifyResult $result, int|string $key) use (&$results, $onResult): void {
                $results[(string) $key] = $result;
                if ($onResult !== null) {
                    $onResult($result);
                }
            },
            'rejected' => static function (mixed $reason, int|string $key) use (&$results, $onResult): void {
                $message = $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason;
                $result = new ProxyVerifyResult((string) $key, ProxyOutcome::NETWORK_ERROR, [], null, 'unexpected: '.$message);
                $results[(string) $key] = $result;
                if ($onResult !== null) {
                    $onResult($result);
                }
            },
        ]);
        $pool->promise()->wait();

        return $results;
    }

    public function extractImagePath(string $html): ?string
    {
        if (preg_match(self::NEXT_DATA_RE, $html, $match) === 1) {
            $data = json_decode($match[1], true);
            if (is_array($data)) {
                $value = $this->findAttr($data, 'ALL_IMAGE_URLS');
                if (is_string($value) && trim($value) !== '') {
                    return trim(explode(';', $value)[0]);
                }
            }
        }

        if (preg_match(self::DIRECT_IMAGE_RE, $html, $match) === 1) {
            return $match[1];
        }

        if (preg_match(self::ATTR_IMAGE_RE, $html, $match) === 1) {
            return trim(explode(';', $match[1])[0]);
        }

        return null;
    }

    public function imageUrlFromPath(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        if (str_starts_with($path, 'http')) {
            return $path;
        }

        return self::IMAGE_BASE.ltrim($path, '/');
    }

    /**
     * @return PromiseInterface<ProxyVerifyResult>
     */
    private function verifyPromise(string $proxyHost): PromiseInterface
    {
        $started = hrtime(true);
        $options = [
            'proxy' => $this->proxyUrl($proxyHost),
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'timeout' => self::REQUEST_TIMEOUT,
            'verify' => true,
            'http_errors' => false,
            'allow_redirects' => true,
            'headers' => self::BROWSER_HEADERS,
        ];

        return $this->client->requestAsync('GET', self::SEARCH_URL, $options)
            ->then(
                fn (ResponseInterface $response): PromiseInterface|ProxyVerifyResult => $this->handleSearchResponse($proxyHost, $response, $started),
                fn (mixed $reason): ProxyVerifyResult => $this->handleSearchFailure($proxyHost, $reason, $started),
            )
            ->then(null, fn (mixed $reason): ProxyVerifyResult => $this->unexpectedFailure($proxyHost, $reason));
    }

    private function handleSearchResponse(string $proxyHost, ResponseInterface $response, int $started): PromiseInterface|ProxyVerifyResult
    {
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $latencyMs = $this->elapsedMs($started);

        if ($this->containsBlockMarker($body)) {
            $searchOutcome = ProxyOutcome::BLOCKED;
        } elseif ($status !== 200) {
            $searchOutcome = $this->classifier->classify($status, null, $body, ProxyTarget::WILLHABEN_SEARCH);
            if ($searchOutcome === ProxyOutcome::SUCCESS) {
                $searchOutcome = ProxyOutcome::TARGET_ERROR;
            }
        } else {
            $classified = $this->classifier->classify($status, null, $body, ProxyTarget::WILLHABEN_SEARCH);
            if ($classified === ProxyOutcome::BLOCKED) {
                $searchOutcome = ProxyOutcome::BLOCKED;
            } elseif (preg_match(self::NEXT_DATA_RE, $body) === 1) {
                $searchOutcome = ProxyOutcome::SUCCESS;
            } else {
                $searchOutcome = ProxyOutcome::TARGET_ERROR;
            }
        }

        $searchAttempt = new ProxyAttemptResult(
            ProxyTarget::WILLHABEN_SEARCH,
            $searchOutcome,
            $status,
            $latencyMs,
            strlen($body),
        );

        if ($searchOutcome !== ProxyOutcome::SUCCESS) {
            $error = match ($searchOutcome) {
                ProxyOutcome::BLOCKED => 'blocked page returned',
                ProxyOutcome::TARGET_ERROR => $status !== 200 ? 'HTTP '.$status : 'missing __NEXT_DATA__',
                default => 'search verification failed',
            };

            return new ProxyVerifyResult(
                $proxyHost,
                $searchOutcome,
                [$searchAttempt],
                null,
                $error,
                $latencyMs,
                false,
                false,
            );
        }

        $imageUrl = $this->imageUrlFromPath($this->extractImagePath($body));
        if ($imageUrl === null) {
            return new ProxyVerifyResult(
                $proxyHost,
                ProxyOutcome::TARGET_ERROR,
                [$searchAttempt],
                null,
                'no image URL found in search response',
                $latencyMs,
                true,
                false,
            );
        }

        return $this->requestImage($proxyHost, $imageUrl, $searchAttempt, $latencyMs);
    }

    /**
     * @return PromiseInterface<ProxyVerifyResult>
     */
    private function requestImage(
        string $proxyHost,
        string $imageUrl,
        ProxyAttemptResult $searchAttempt,
        int $searchLatencyMs,
    ): PromiseInterface {
        $started = hrtime(true);
        $headers = array_merge(self::BROWSER_HEADERS, [
            'Accept' => 'image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
            'Referer' => 'https://www.willhaben.at/',
            'Sec-Fetch-Dest' => 'image',
            'Sec-Fetch-Mode' => 'no-cors',
            'Sec-Fetch-Site' => 'same-site',
            'Range' => 'bytes=0-65535',
        ]);
        $options = [
            'proxy' => $this->proxyUrl($proxyHost),
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'timeout' => self::REQUEST_TIMEOUT,
            'verify' => true,
            'http_errors' => false,
            'allow_redirects' => true,
            'headers' => $headers,
        ];

        return $this->client->requestAsync('GET', $imageUrl, $options)
            ->then(
                fn (ResponseInterface $response): ProxyVerifyResult => $this->handleImageResponse($proxyHost, $response, $started, $searchAttempt, $imageUrl, $searchLatencyMs),
                fn (mixed $reason): ProxyVerifyResult => $this->handleImageFailure($proxyHost, $reason, $started, $searchAttempt, $imageUrl, $searchLatencyMs),
            );
    }

    private function handleImageResponse(
        string $proxyHost,
        ResponseInterface $response,
        int $started,
        ProxyAttemptResult $searchAttempt,
        string $imageUrl,
        int $searchLatencyMs,
    ): ProxyVerifyResult {
        $status = $response->getStatusCode();
        $content = (string) $response->getBody();
        $latencyMs = $this->elapsedMs($started);
        $contentType = strtolower($response->getHeaderLine('Content-Type'));
        $magicOk = $this->hasImageMagic($content);
        $error = null;

        if ($this->containsBlockMarker($content)) {
            $outcome = ProxyOutcome::BLOCKED;
            $error = 'blocked page returned';
        } else {
            $outcome = $this->classifier->classify($status, null, $content, ProxyTarget::WILLHABEN_IMAGE);
            if ($outcome === ProxyOutcome::SUCCESS) {
                $valid = in_array($status, [200, 206], true)
                    && str_starts_with($contentType, 'image/')
                    && $magicOk;
                if (!$valid) {
                    $outcome = ProxyOutcome::TARGET_ERROR;
                    $error = sprintf(
                        'HTTP %d, content-type=%s, magic_ok=%s',
                        $status,
                        $contentType !== '' ? $contentType : 'none',
                        $magicOk ? 'true' : 'false',
                    );
                }
            }
        }

        $imageAttempt = new ProxyAttemptResult(
            ProxyTarget::WILLHABEN_IMAGE,
            $outcome,
            $status,
            $latencyMs,
            strlen($content),
        );
        $overall = $this->combineOutcomes($searchAttempt->outcome, $outcome);

        return new ProxyVerifyResult(
            $proxyHost,
            $overall,
            [$searchAttempt, $imageAttempt],
            $imageUrl,
            $error,
            $searchLatencyMs,
            true,
            $outcome === ProxyOutcome::SUCCESS,
        );
    }

    private function handleImageFailure(
        string $proxyHost,
        mixed $reason,
        int $started,
        ProxyAttemptResult $searchAttempt,
        string $imageUrl,
        int $searchLatencyMs,
    ): ProxyVerifyResult {
        $latencyMs = $this->elapsedMs($started);
        $error = $this->formatError($reason);
        $status = $reason instanceof RequestException && $reason->getResponse() !== null
            ? $reason->getResponse()->getStatusCode()
            : null;
        $outcome = $this->classifier->classify($status, $error, null, ProxyTarget::WILLHABEN_IMAGE);
        $imageAttempt = new ProxyAttemptResult(
            ProxyTarget::WILLHABEN_IMAGE,
            $outcome,
            $status,
            $latencyMs,
            null,
        );
        $overall = $this->combineOutcomes($searchAttempt->outcome, $outcome);

        return new ProxyVerifyResult(
            $proxyHost,
            $overall,
            [$searchAttempt, $imageAttempt],
            $imageUrl,
            $error,
            $searchLatencyMs,
            true,
            false,
        );
    }

    private function handleSearchFailure(string $proxyHost, mixed $reason, int $started): ProxyVerifyResult
    {
        $latencyMs = $this->elapsedMs($started);
        $error = $this->formatError($reason);
        $status = $reason instanceof RequestException && $reason->getResponse() !== null
            ? $reason->getResponse()->getStatusCode()
            : null;
        $outcome = $this->classifier->classify($status, $error, null, ProxyTarget::WILLHABEN_SEARCH);
        $attempt = new ProxyAttemptResult(
            ProxyTarget::WILLHABEN_SEARCH,
            $outcome,
            $status,
            $latencyMs,
            null,
        );

        return new ProxyVerifyResult(
            $proxyHost,
            $outcome,
            [$attempt],
            null,
            $error,
            $latencyMs,
            false,
            false,
        );
    }

    private function unexpectedFailure(string $proxyHost, mixed $reason): ProxyVerifyResult
    {
        return new ProxyVerifyResult(
            $proxyHost,
            ProxyOutcome::NETWORK_ERROR,
            [],
            null,
            'unexpected: '.$this->formatError($reason),
        );
    }

    private function combineOutcomes(ProxyOutcome ...$outcomes): ProxyOutcome
    {
        if (in_array(ProxyOutcome::BLOCKED, $outcomes, true)) {
            return ProxyOutcome::BLOCKED;
        }

        if (in_array(ProxyOutcome::NETWORK_ERROR, $outcomes, true)) {
            return ProxyOutcome::NETWORK_ERROR;
        }

        foreach ($outcomes as $outcome) {
            if ($outcome !== ProxyOutcome::SUCCESS) {
                return ProxyOutcome::TARGET_ERROR;
            }
        }

        return ProxyOutcome::SUCCESS;
    }

    private function findAttr(mixed $node, string $name): mixed
    {
        if (!is_array($node)) {
            return null;
        }

        if (($node['name'] ?? null) === $name) {
            $values = $node['values'] ?? null;
            if (is_array($values) && $values !== []) {
                if (array_is_list($values)) {
                    return $values[0];
                }

                return array_values($values)[0];
            }
        }

        foreach ($node as $value) {
            $found = $this->findAttr($value, $name);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function hasImageMagic(string $content): bool
    {
        return str_starts_with($content, "\xFF\xD8\xFF")
            || str_starts_with($content, "\x89PNG\r\n\x1A\n")
            || (substr($content, 0, 4) === 'RIFF' && substr($content, 8, 4) === 'WEBP')
            || substr($content, 0, 4) === 'GIF8';
    }

    private function containsBlockMarker(string $text): bool
    {
        foreach (self::BLOCK_MARKERS as $marker) {
            if (str_contains($text, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function formatError(mixed $reason): string
    {
        return $reason instanceof \Throwable
            ? $reason::class.': '.$reason->getMessage()
            : (string) $reason;
    }

    private function proxyUrl(string $proxyHost): string
    {
        if (str_starts_with($proxyHost, 'http://') || str_starts_with($proxyHost, 'https://')) {
            return $proxyHost;
        }

        return 'http://'.$proxyHost;
    }

    private function elapsedMs(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
