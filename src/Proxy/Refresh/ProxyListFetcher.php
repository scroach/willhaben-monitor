<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

final class ProxyListFetcher
{
    public const USER_AGENT = 'willhaben-proxy-refresh/1.0';

    /** @var array<string, string> */
    public const SOURCES = [
        'thespeedx' => 'https://raw.githubusercontent.com/TheSpeedX/PROXY-List/master/http.txt',
        'monosans' => 'https://raw.githubusercontent.com/monosans/proxy-list/main/proxies/http.txt',
        'proxyscrape' => 'https://api.proxyscrape.com/v2/?request=getproxies&protocol=http&timeout=10000&country=all&ssl=all&anonymity=all',
        'proxy-list.download' => 'https://www.proxy-list.download/api/v1/get?type=http',
        'proxifly' => 'https://raw.githubusercontent.com/proxifly/free-proxy-list/main/proxies/protocols/http/data.txt',
        'openproxylist' => 'https://openproxylist.xyz/http.txt',
        'clarketm' => 'https://raw.githubusercontent.com/clarketm/proxy-list/master/proxy-list-raw.txt',
        'databay-labs' => 'https://raw.githubusercontent.com/databay-labs/free-proxy-list/master/http.txt',
        'roosterkid' => 'https://raw.githubusercontent.com/roosterkid/openproxylist/main/HTTPS_RAW.txt',
    ];

    private const TIMEOUT = 30.0;

    public function __construct(
        private readonly ClientInterface $client,
        private readonly ProxyListParser $parser,
    ) {
    }

    public function fetch(): ProxyListFetchResult
    {
        $entriesBySource = [];
        $sourceStatus = [];
        $candidates = [];

        foreach (self::SOURCES as $name => $url) {
            $text = '';
            try {
                $response = $this->client->request('GET', $url, [
                    'timeout' => self::TIMEOUT,
                    'verify' => true,
                    'headers' => ['User-Agent' => self::USER_AGENT],
                ]);
                $text = (string) $response->getBody();
                $status = 'HTTP '.$response->getStatusCode();
            } catch (GuzzleException $exception) {
                if ($exception instanceof RequestException && $exception->getResponse() !== null) {
                    $text = (string) $exception->getResponse()->getBody();
                }
                $status = 'ERROR: '.$exception->getMessage();
            }

            $entries = $this->parser->parse($text);
            $entriesBySource[$name] = $entries;
            $sourceStatus[$name] = $status;

            foreach ($entries as $entry) {
                $candidates[$entry] ??= $name;
            }
        }

        ksort($candidates);

        return new ProxyListFetchResult($entriesBySource, $sourceStatus, $candidates);
    }
}
