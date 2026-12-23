<?php

declare(strict_types=1);

namespace App\Tests;

use App\ImmobilienScout24Scraper;
use App\Kernel;
use App\Proxy\RetryPolicy;
use App\Tests\Proxy\FixedRandomSource;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ImmobilienScout24ScraperTest extends TestCase
{
    public function testSearchRetriesOn429ThenSucceeds(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(429, [], 'Too Many Requests'),
            new Response(200, ['Content-Type' => 'application/json'], $this->graphqlBody()),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $sleeps = [];
        $kernel = $this->createStub(Kernel::class);
        $kernel->method('getProjectDir')->willReturn(sys_get_temp_dir());

        $scraper = new class(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(LoggerInterface::class),
            $kernel,
            new Client(['handler' => $stack]),
            $sleeps,
        ) extends ImmobilienScout24Scraper {
            /** @var list<float> */
            public array $sleeps = [];

            public function __construct(
                EntityManagerInterface $entityManager,
                LoggerInterface $logger,
                Kernel $kernel,
                private readonly Client $testClient,
                array &$sleeps,
            ) {
                parent::__construct($entityManager, $logger, $kernel);
                $this->sleeps = &$sleeps;
            }

            protected function createClient(): Client
            {
                return $this->testClient;
            }

            protected function createRetryPolicy(): RetryPolicy
            {
                return new RetryPolicy(
                    3,
                    function (float $seconds): void {
                        $this->sleeps[] = $seconds;
                    },
                    new FixedRandomSource([0.5]),
                );
            }
        };

        $result = $scraper->doSearchRequest(
            'https://www.immobilienscout24.at/regional/steiermark/haus-kaufen',
            1,
        );

        $this->assertSame(1, $result->getCurrentPage());
        $this->assertSame(1, $result->getTotalHits());
        $this->assertCount(2, $history);
        $this->assertSame([30.0], $sleeps);
    }

    private function graphqlBody(): string
    {
        return (string) json_encode([
            'data' => [
                'getDataByURL' => [
                    'results' => [
                        'totalHits' => 1,
                        'pagination' => [
                            'pageIndex' => 0,
                            'totalPages' => 1,
                        ],
                        'hits' => [
                            [
                                'exposeId' => '12345',
                                'headline' => 'Test listing',
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }
}
