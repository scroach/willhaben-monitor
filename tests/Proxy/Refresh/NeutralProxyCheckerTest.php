<?php

declare(strict_types=1);

namespace App\Tests\Proxy\Refresh;

use App\Enum\ProxyOutcome;
use App\Proxy\ProxyOutcomeClassifier;
use App\Proxy\Refresh\NeutralProxyChecker;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class NeutralProxyCheckerTest extends TestCase
{
    private const LOCAL_IP = '198.51.100.99';

    public function testSuccessfulNeutralCheck(): void
    {
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"ip":"203.0.113.5"}'),
        ]);
        $checker = $this->checker($mock);

        $result = $checker->checkOne('203.0.113.10:8080', self::LOCAL_IP);

        $this->assertSame(ProxyOutcome::SUCCESS, $result->outcome);
        $this->assertSame('203.0.113.5', $result->egressIp);
        $this->assertSame(200, $result->status);
        $this->assertNotNull($result->latencyMs);
        $this->assertSame(strlen('{"ip":"203.0.113.5"}'), $result->bytes);

        $options = $mock->getLastOptions();
        $this->assertSame('http://203.0.113.10:8080', $options['proxy']);
        $this->assertTrue($options['verify']);
    }

    public function testNetworkErrorIsClassifiedAsNetworkError(): void
    {
        $mock = new MockHandler([
            new ConnectException('Connection refused', new Request('GET', NeutralProxyChecker::TEST_URL)),
        ]);
        $checker = $this->checker($mock);

        $result = $checker->checkOne('203.0.113.10:8080', self::LOCAL_IP);

        $this->assertSame(ProxyOutcome::NETWORK_ERROR, $result->outcome);
        $this->assertNull($result->status);
        $this->assertStringContainsString('ConnectException', (string) $result->error);
    }

    public function testBlockMarkerInBodyIsBlocked(): void
    {
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'text/html'], '<html>IP address is blocked</html>'),
        ]);
        $checker = $this->checker($mock);

        $result = $checker->checkOne('203.0.113.10:8080', self::LOCAL_IP);

        $this->assertSame(ProxyOutcome::BLOCKED, $result->outcome);
        $this->assertSame(200, $result->status);
    }

    public function testTarget404IsTargetError(): void
    {
        $mock = new MockHandler([
            new Response(404, [], 'Not found'),
        ]);
        $checker = $this->checker($mock);

        $result = $checker->checkOne('203.0.113.10:8080', self::LOCAL_IP);

        $this->assertSame(ProxyOutcome::TARGET_ERROR, $result->outcome);
        $this->assertSame(404, $result->status);
    }

    public function testEgressMatchingLocalIpIsNetworkError(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{"ip":"198.51.100.99"}'),
        ]);
        $checker = $this->checker($mock);

        $result = $checker->checkOne('203.0.113.10:8080', self::LOCAL_IP);

        $this->assertSame(ProxyOutcome::NETWORK_ERROR, $result->outcome);
        $this->assertNull($result->egressIp);
    }

    public function testInvalidJsonBodyIsNetworkError(): void
    {
        $mock = new MockHandler([
            new Response(200, [], 'not json'),
        ]);
        $checker = $this->checker($mock);

        $result = $checker->checkOne('203.0.113.10:8080', self::LOCAL_IP);

        $this->assertSame(ProxyOutcome::NETWORK_ERROR, $result->outcome);
    }

    public function testDiscoverLocalEgressIp(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{"ip":"198.51.100.99"}'),
        ]);
        $checker = $this->checker($mock);

        $this->assertSame('198.51.100.99', $checker->discoverLocalEgressIp());
    }

    public function testBatchReturnsResultsKeyedByProxyHost(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{"ip":"203.0.113.5"}'),
            new Response(404, [], 'Not found'),
        ]);
        $checker = $this->checker($mock);

        $results = $checker->checkBatch(
            ['203.0.113.10:8080', '203.0.113.11:8080'],
            self::LOCAL_IP,
            2,
            30,
        );

        $this->assertCount(2, $results);
        $this->assertSame(ProxyOutcome::SUCCESS, $results['203.0.113.10:8080']->outcome);
        $this->assertSame(ProxyOutcome::TARGET_ERROR, $results['203.0.113.11:8080']->outcome);
    }

    private function checker(MockHandler $mock): NeutralProxyChecker
    {
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        return new NeutralProxyChecker($client, new ProxyOutcomeClassifier());
    }
}
