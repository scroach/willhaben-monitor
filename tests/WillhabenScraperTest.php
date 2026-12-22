<?php

declare(strict_types=1);

namespace App\Tests;

use App\Kernel;
use App\WillhabenScraper;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;

final class WillhabenScraperTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/willhaben-test-'.bin2hex(random_bytes(6));
        mkdir($this->projectDir, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testFetchRandomProxyThrowsAfterEmptyRefetch(): void
    {
        $scraper = new class(
            $this->createStub(EntityManagerInterface::class),
            [],
            $this->createStub(MessageBusInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->kernel(),
        ) extends WillhabenScraper {
            public int $fetchCount = 0;

            protected function fetchProxies(): array
            {
                $this->fetchCount++;

                return [];
            }
        };

        try {
            $this->invokePrivate($scraper, 'fetchRandomProxy');
            $this->fail('Expected a RuntimeException when no proxies are available.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('No proxies available', $exception->getMessage());
        }

        $this->assertSame(1, $scraper->fetchCount);
    }

    public function testFetchRandomProxyUsesRefetchedProxy(): void
    {
        $scraper = new class(
            $this->createStub(EntityManagerInterface::class),
            [],
            $this->createStub(MessageBusInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->kernel(),
        ) extends WillhabenScraper {
            public int $fetchCount = 0;

            protected function fetchProxies(): array
            {
                $this->fetchCount++;

                return ['http://proxy.example:8080'];
            }
        };

        $proxy = $this->invokePrivate($scraper, 'fetchRandomProxy');

        $this->assertSame('http://proxy.example:8080', $proxy);
        $this->assertSame(1, $scraper->fetchCount);
    }

    public function testDoSearchRequestStopsAfterMaxRetriesWhenAllProxiesAreBlocked(): void
    {
        $mock = new MockHandler(array_fill(0, 3, new Response(403, [], 'IP address is blocked')));
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $scraper = new class(
            $this->createStub(EntityManagerInterface::class),
            ['http://proxy-1.example:8080', 'http://proxy-2.example:8080', 'http://proxy-3.example:8080'],
            $this->createStub(MessageBusInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->kernel(),
        ) extends WillhabenScraper {
            public Client $testClient;

            protected function createSearchClient(): Client
            {
                return $this->testClient;
            }
        };
        $scraper->testClient = $client;

        try {
            $scraper->doSearchRequest('https://www.willhaben.at/iad/immobilien/haus-kaufen/haus-angebote', 1);
            $this->fail('Expected a RuntimeException after exhausting retries.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('after 3 proxy attempts', $exception->getMessage());
        }

        $this->assertSame(0, $mock->count());
    }

    public function testLogProxyWritesStatsUnderVarWithSanePermissions(): void
    {
        $scraper = new class(
            $this->createStub(EntityManagerInterface::class),
            ['http://proxy.example:8080'],
            $this->createStub(MessageBusInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->kernel(),
        ) extends WillhabenScraper {
        };

        $this->invokePrivate($scraper, 'logProxy', 'http://proxy.example:8080', true);

        $statsFile = $this->projectDir.'/var/proxies_stats.txt';
        $this->assertFileExists($statsFile);
        $stats = json_decode((string) file_get_contents($statsFile), true);
        $this->assertSame(1, $stats['http://proxy.example:8080']['good']);
        $this->assertSame(0664, fileperms($statsFile) & 0777);
    }

    private function kernel(): Kernel
    {
        $kernel = $this->createStub(Kernel::class);
        $kernel->method('getProjectDir')->willReturn($this->projectDir);

        return $kernel;
    }

    private function invokePrivate(object $object, string $method, mixed ...$args): mixed
    {
        $reflection = new \ReflectionMethod($object, $method);

        return $reflection->invoke($object, ...$args);
    }
}
