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

final class NeutralProxyChecker
{
    public const TEST_URL = 'https://api.ipify.org?format=json';
    public const USER_AGENT = 'willhaben-proxy-prefilter/1.0';
    public const CONNECT_TIMEOUT = 8.0;
    public const READ_TIMEOUT = 8.0;

    private const LOCAL_TIMEOUT = 15.0;
    private const REQUEST_TIMEOUT = self::CONNECT_TIMEOUT + self::READ_TIMEOUT;

    public function __construct(
        private readonly ClientInterface $client,
        private readonly ProxyOutcomeClassifier $classifier,
    ) {
    }

    public function discoverLocalEgressIp(): string
    {
        $response = $this->client->request('GET', self::TEST_URL, [
            'timeout' => self::LOCAL_TIMEOUT,
            'verify' => true,
            'headers' => [
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'application/json',
            ],
        ]);
        $body = (string) $response->getBody();
        $data = json_decode($body, true);
        $ip = is_array($data) ? ($data['ip'] ?? null) : null;

        if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new \RuntimeException('Neutral endpoint did not return a valid IP address.');
        }

        return $ip;
    }

    public function checkOne(string $proxyHost, string $localIp): ProxyCheckResult
    {
        return $this->checkPromise($proxyHost, $localIp)->wait();
    }

    /**
     * @param list<string>                   $proxyHosts
     * @param callable(ProxyCheckResult):void|null $onResult
     *
     * @return array<string, ProxyCheckResult>
     */
    public function checkBatch(
        array $proxyHosts,
        string $localIp,
        int $concurrency = 60,
        int $maxSeconds = 300,
        ?callable $onResult = null,
    ): array {
        $results = [];
        if ($proxyHosts === []) {
            return $results;
        }

        $started = hrtime(true);
        $requests = (function () use ($proxyHosts, $localIp, $maxSeconds, $started): \Generator {
            foreach ($proxyHosts as $proxyHost) {
                if ($maxSeconds > 0 && (hrtime(true) - $started) / 1e9 >= $maxSeconds) {
                    break;
                }

                yield $proxyHost => fn (array $options = []): PromiseInterface => $this->checkPromise($proxyHost, $localIp);
            }
        })();

        $pool = new Pool($this->client, $requests, [
            'concurrency' => max(1, $concurrency),
            'fulfilled' => static function (ProxyCheckResult $result, int|string $key) use (&$results, $onResult): void {
                $results[(string) $key] = $result;
                if ($onResult !== null) {
                    $onResult($result);
                }
            },
            'rejected' => static function (mixed $reason, int|string $key) use (&$results, $onResult): void {
                $message = $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason;
                $result = new ProxyCheckResult((string) $key, ProxyOutcome::NETWORK_ERROR, null, null, null, null, 'unexpected: '.$message);
                $results[(string) $key] = $result;
                if ($onResult !== null) {
                    $onResult($result);
                }
            },
        ]);
        $pool->promise()->wait();

        return $results;
    }

    /**
     * @return PromiseInterface<ProxyCheckResult>
     */
    private function checkPromise(string $proxyHost, string $localIp): PromiseInterface
    {
        $started = hrtime(true);
        $options = [
            'proxy' => $this->proxyUrl($proxyHost),
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'timeout' => self::REQUEST_TIMEOUT,
            'verify' => true,
            'http_errors' => false,
            'headers' => [
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'application/json',
            ],
        ];

        return $this->client->requestAsync('GET', self::TEST_URL, $options)->then(
            fn (ResponseInterface $response): ProxyCheckResult => $this->resultFromResponse($proxyHost, $localIp, $response, $started),
            fn (mixed $reason): ProxyCheckResult => $this->resultFromError($proxyHost, $reason, $started),
        );
    }

    private function resultFromResponse(
        string $proxyHost,
        string $localIp,
        ResponseInterface $response,
        int $started,
    ): ProxyCheckResult {
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $latencyMs = $this->elapsedMs($started);
        $outcome = $this->classifier->classify($status, null, $body, ProxyTarget::NEUTRAL);
        $egressIp = null;
        $error = null;

        if ($outcome === ProxyOutcome::SUCCESS) {
            if ($status !== 200) {
                $outcome = ProxyOutcome::TARGET_ERROR;
                $error = 'unexpected HTTP '.$status;
            } else {
                $data = json_decode($body, true);
                $ip = is_array($data) ? ($data['ip'] ?? null) : null;
                if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                    $outcome = ProxyOutcome::NETWORK_ERROR;
                    $error = 'invalid egress IP response';
                } elseif ($ip === $localIp) {
                    $outcome = ProxyOutcome::NETWORK_ERROR;
                    $error = 'proxy egress matches local IP';
                } else {
                    $egressIp = $ip;
                }
            }
        }

        return new ProxyCheckResult($proxyHost, $outcome, $status, $latencyMs, strlen($body), $egressIp, $error);
    }

    private function resultFromError(string $proxyHost, mixed $reason, int $started): ProxyCheckResult
    {
        $status = null;
        if ($reason instanceof RequestException && $reason->getResponse() !== null) {
            $status = $reason->getResponse()->getStatusCode();
        }
        $error = $reason instanceof \Throwable
            ? $reason::class.': '.$reason->getMessage()
            : (string) $reason;

        $outcome = $this->classifier->classify($status, $error, null, ProxyTarget::NEUTRAL);

        return new ProxyCheckResult($proxyHost, $outcome, $status, $this->elapsedMs($started), null, null, $error);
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
