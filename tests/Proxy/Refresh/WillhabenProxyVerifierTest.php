<?php

declare(strict_types=1);

namespace App\Tests\Proxy\Refresh;

use App\Enum\ProxyOutcome;
use App\Enum\ProxyTarget;
use App\Proxy\ProxyOutcomeClassifier;
use App\Proxy\Refresh\WillhabenProxyVerifier;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class WillhabenProxyVerifierTest extends TestCase
{
    public function testSearchAndImageSuccess(): void
    {
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'text/html'], $this->searchHtml('example.jpg')),
            new Response(200, ['Content-Type' => 'image/jpeg'], "\xFF\xD8\xFF\xE0image-bytes"),
        ]);
        $verifier = $this->verifier($mock);

        $result = $verifier->verifyOne('203.0.113.10:8080');

        $this->assertSame(ProxyOutcome::SUCCESS, $result->outcome);
        $this->assertTrue($result->searchOk);
        $this->assertTrue($result->imageOk);
        $this->assertSame('https://cache.willhaben.at/mmo/example.jpg', $result->imageUrl);
        $this->assertCount(2, $result->attempts);
        $this->assertSame(ProxyTarget::WILLHABEN_SEARCH, $result->attempts[0]->target);
        $this->assertSame(ProxyOutcome::SUCCESS, $result->attempts[0]->outcome);
        $this->assertSame(ProxyTarget::WILLHABEN_IMAGE, $result->attempts[1]->target);
        $this->assertSame(ProxyOutcome::SUCCESS, $result->attempts[1]->outcome);
        $this->assertSame(200, $result->attempts[1]->status);

        $options = $mock->getLastOptions();
        $this->assertSame('http://203.0.113.10:8080', $options['proxy']);
        $this->assertTrue($options['verify']);
        $lastRequest = $mock->getLastRequest();
        $this->assertNotNull($lastRequest);
        $this->assertSame('bytes=0-65535', $lastRequest->getHeaderLine('Range'));
        $this->assertSame('image', $lastRequest->getHeaderLine('Sec-Fetch-Dest'));
    }

    public function testSearchNetworkError(): void
    {
        $mock = new MockHandler([
            new ConnectException('Connection refused', new Request('GET', WillhabenProxyVerifier::SEARCH_URL)),
        ]);
        $verifier = $this->verifier($mock);

        $result = $verifier->verifyOne('203.0.113.10:8080');

        $this->assertSame(ProxyOutcome::NETWORK_ERROR, $result->outcome);
        $this->assertFalse($result->searchOk);
        $this->assertFalse($result->imageOk);
        $this->assertCount(1, $result->attempts);
        $this->assertSame(ProxyOutcome::NETWORK_ERROR, $result->attempts[0]->outcome);
    }

    public function testBlockMarkerInSearchBody(): void
    {
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'text/html'], '<html><body>Just a moment...</body></html>'),
        ]);
        $verifier = $this->verifier($mock);

        $result = $verifier->verifyOne('203.0.113.10:8080');

        $this->assertSame(ProxyOutcome::BLOCKED, $result->outcome);
        $this->assertCount(1, $result->attempts);
        $this->assertSame(ProxyOutcome::BLOCKED, $result->attempts[0]->outcome);
        $this->assertSame(ProxyTarget::WILLHABEN_SEARCH, $result->attempts[0]->target);
    }

    public function testSearch404IsTargetError(): void
    {
        $mock = new MockHandler([
            new Response(404, [], 'Not found'),
        ]);
        $verifier = $this->verifier($mock);

        $result = $verifier->verifyOne('203.0.113.10:8080');

        $this->assertSame(ProxyOutcome::TARGET_ERROR, $result->outcome);
        $this->assertCount(1, $result->attempts);
        $this->assertSame(ProxyOutcome::TARGET_ERROR, $result->attempts[0]->outcome);
        $this->assertSame(404, $result->attempts[0]->status);
    }

    public function testImageNetworkErrorIsReportedInSecondAttempt(): void
    {
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'text/html'], $this->searchHtml('example.jpg')),
            new ConnectException('Connection reset', new Request('GET', 'https://cache.willhaben.at/mmo/example.jpg')),
        ]);
        $verifier = $this->verifier($mock);

        $result = $verifier->verifyOne('203.0.113.10:8080');

        $this->assertSame(ProxyOutcome::NETWORK_ERROR, $result->outcome);
        $this->assertTrue($result->searchOk);
        $this->assertFalse($result->imageOk);
        $this->assertCount(2, $result->attempts);
        $this->assertSame(ProxyOutcome::SUCCESS, $result->attempts[0]->outcome);
        $this->assertSame(ProxyOutcome::NETWORK_ERROR, $result->attempts[1]->outcome);
        $this->assertSame(ProxyTarget::WILLHABEN_IMAGE, $result->attempts[1]->target);
    }

    public function testImageInvalidContentIsTargetError(): void
    {
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'text/html'], $this->searchHtml('example.jpg')),
            new Response(200, ['Content-Type' => 'text/html'], 'not an image'),
        ]);
        $verifier = $this->verifier($mock);

        $result = $verifier->verifyOne('203.0.113.10:8080');

        $this->assertSame(ProxyOutcome::TARGET_ERROR, $result->outcome);
        $this->assertCount(2, $result->attempts);
        $this->assertSame(ProxyOutcome::TARGET_ERROR, $result->attempts[1]->outcome);
    }

    public function testExtractsDirectImageFallback(): void
    {
        $verifier = $this->verifier(new MockHandler());
        $html = '<img src="https://cache.willhaben.at/mmo/abc/def.jpg">';

        $this->assertSame('abc/def.jpg', $verifier->extractImagePath($html));
        $this->assertSame(
            'https://cache.willhaben.at/mmo/abc/def.jpg',
            $verifier->imageUrlFromPath('abc/def.jpg'),
        );
    }

    private function verifier(MockHandler $mock): WillhabenProxyVerifier
    {
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        return new WillhabenProxyVerifier($client, new ProxyOutcomeClassifier());
    }

    private function searchHtml(string $imagePath): string
    {
        $payload = json_encode([
            'props' => [
                'pageProps' => [
                    'attributes' => [
                        'attribute' => [
                            [
                                'name' => 'ALL_IMAGE_URLS',
                                'values' => ['1' => $imagePath.';other.jpg'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        return '<html><head><script id="__NEXT_DATA__" type="application/json">'.$payload.'</script></head><body>ok</body></html>';
    }
}
