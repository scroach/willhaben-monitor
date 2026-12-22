<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Listing;
use App\Entity\ProxyAttempt;
use App\Entity\ProxyState;
use App\Enum\ProxyHealth;
use App\Enum\ProxyOutcome;
use App\Enum\ProxyTarget;
use App\Enum\ProxyTier;
use App\Kernel;
use App\Proxy\CooldownCalculator;
use App\Proxy\ProxyOutcomeClassifier;
use App\Proxy\ProxySelector;
use App\Proxy\ProxyStateUpdater;
use App\Repository\ProxyAttemptRepository;
use App\Repository\ProxyStateRepository;
use App\Tests\Proxy\FixedClock;
use App\Tests\Proxy\FixedRandomSource;
use App\WillhabenScraper;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;

final class WillhabenScraperTest extends TestCase
{
    private const SEARCH_URL = 'https://www.willhaben.at/iad/immobilien/haus-kaufen/haus-angebote';

    private string $projectDir;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/willhaben-test-'.bin2hex(random_bytes(6));
        mkdir($this->projectDir, 0777, true);
        $this->now = new \DateTimeImmutable('2026-12-23 12:00:00');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testSearchFallsBackToSecondProxyWhenFirstIsBlocked(): void
    {
        $first = $this->proxyState('203.0.113.1:8080');
        $second = $this->proxyState('203.0.113.2:8080');
        $freeStates = [$first, $second];
        $directState = null;
        $attempts = [];
        $history = [];

        $client = $this->mockClient([
            new Response(403, [], 'IP address is blocked'),
            new Response(200, [], $this->searchHtml()),
        ], $history);
        $mock = $this->lastMock;

        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $this->attemptRepository($attempts),
            $client,
            null,
        );

        $result = $scraper->doSearchRequest(self::SEARCH_URL, 1);

        $this->assertSame(1, $result->getCurrentPage());
        $this->assertCount(2, $history);
        $this->assertSame('http://203.0.113.1:8080', $history[0]['options']['proxy']);
        $this->assertSame('http://203.0.113.2:8080', $history[1]['options']['proxy']);
        $this->assertSame(0, $mock->count());

        $this->assertCount(2, $attempts);
        $this->assertSame('203.0.113.1:8080', $attempts[0]->getProxyHost());
        $this->assertSame(ProxyTarget::WILLHABEN_SEARCH, $attempts[0]->getTarget());
        $this->assertSame(ProxyOutcome::BLOCKED, $attempts[0]->getOutcome());
        $this->assertSame('203.0.113.2:8080', $attempts[1]->getProxyHost());
        $this->assertSame(ProxyOutcome::SUCCESS, $attempts[1]->getOutcome());

        $this->assertSame(ProxyHealth::COOLING, $first->getState());
        $this->assertEquals($this->now->modify('+3600 seconds'), $first->getCooldownUntil());
        $this->assertSame(ProxyHealth::HEALTHY, $second->getState());
        $this->assertSame(1, $second->getSuccessCount());
    }

    public function testSearchFailsBoundedWithoutDirectFallbackWhenAllProxiesAreBlocked(): void
    {
        $freeStates = [];
        for ($i = 1; $i <= 6; $i++) {
            $freeStates[] = $this->proxyState('203.0.113.'.$i.':8080');
        }
        $directState = null;
        $attempts = [];
        $history = [];

        $client = $this->mockClient(array_fill(0, 6, new Response(403, [], 'IP-Adresse wurde blockiert')), $history);
        $mock = $this->lastMock;
        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $this->attemptRepository($attempts),
            $client,
            null,
        );

        try {
            $scraper->doSearchRequest(self::SEARCH_URL, 1);
            $this->fail('Expected a RuntimeException after exhausting retries.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('after 5 proxy attempts', $exception->getMessage());
        }

        $this->assertCount(5, $history);
        $this->assertSame(1, $mock->count());
        foreach ($history as $transaction) {
            $this->assertArrayHasKey('proxy', $transaction['options']);
            $this->assertNotSame('', $transaction['options']['proxy']);
        }

        $this->assertCount(5, $attempts);
        $hosts = [];
        foreach ($attempts as $attempt) {
            $this->assertSame(ProxyTarget::WILLHABEN_SEARCH, $attempt->getTarget());
            $this->assertSame(ProxyOutcome::BLOCKED, $attempt->getOutcome());
            $hosts[] = $attempt->getProxyHost();
        }
        $this->assertCount(5, array_unique($hosts));
    }

    public function testEmptyProxyPoolFailsWithRefreshHint(): void
    {
        $freeStates = [];
        $directState = null;
        $attempts = [];
        $history = [];
        $client = $this->mockClient([], $history);
        $mock = $this->lastMock;
        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $this->attemptRepository($attempts),
            $client,
            null,
        );

        try {
            $scraper->doSearchRequest(self::SEARCH_URL, 1);
            $this->fail('Expected a RuntimeException when the proxy pool is empty.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('app:proxies:refresh', $exception->getMessage());
        }

        $this->assertSame([], $history);
        $this->assertSame(0, $mock->count());
        $this->assertSame([], $attempts);
    }

    public function testImageSkipsDirectDuringCooldownAndUsesFreeProxy(): void
    {
        $directState = $this->directState()
            ->setState(ProxyHealth::COOLING)
            ->setCooldownUntil($this->now->modify('+600 seconds'));
        $freeStates = [$this->proxyState('203.0.113.10:8080')];
        $attempts = [];
        $history = [];

        $this->mockClient([
            new Response(200, ['Content-Type' => 'image/jpeg'], "\xFF\xD8\xFF\xE0jpeg"),
        ], $history);
        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $this->attemptRepository($attempts),
            null,
            $this->lastStack,
        );

        $scraper->fetchImage($this->listingWithImage('test.jpg'));

        $this->assertCount(1, $history);
        $this->assertSame('http://203.0.113.10:8080', $history[0]['options']['proxy']);
        $this->assertFileExists($this->projectDir.'/public/willhaben_images/test.jpg');
        $this->assertCount(1, $attempts);
        $this->assertSame(ProxyTarget::WILLHABEN_IMAGE, $attempts[0]->getTarget());
        $this->assertSame(ProxyOutcome::SUCCESS, $attempts[0]->getOutcome());
        $this->assertSame('203.0.113.10:8080', $attempts[0]->getProxyHost());
        $this->assertEquals($this->now->modify('+600 seconds'), $directState->getCooldownUntil());
    }

    public function testImageDirect403WritesCooldownStateAndFallsBackToFreeProxy(): void
    {
        $directState = null;
        $freeStates = [$this->proxyState('203.0.113.20:8080')];
        $attempts = [];
        $history = [];

        $this->mockClient([
            new Response(403, [], 'IP address is blocked'),
            new Response(200, ['Content-Type' => 'image/jpeg'], "\xFF\xD8\xFF\xE0jpeg"),
        ], $history);
        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $this->attemptRepository($attempts),
            null,
            $this->lastStack,
        );

        $scraper->fetchImage($this->listingWithImage('fallback.jpg'));

        $this->assertCount(2, $history);
        $this->assertSame('', $history[0]['options']['proxy']);
        $this->assertSame('http://203.0.113.20:8080', $history[1]['options']['proxy']);
        $this->assertFileExists($this->projectDir.'/public/willhaben_images/fallback.jpg');

        $this->assertNotNull($directState);
        $this->assertSame(ProxyState::DIRECT_KEY, $directState->getProxyUrl());
        $this->assertSame(ProxyTier::FREE, $directState->getTier());
        $this->assertSame(ProxyState::DIRECT_SOURCE, $directState->getSource());
        $this->assertSame(ProxyHealth::COOLING, $directState->getState());
        $this->assertEquals($this->now->modify('+3600 seconds'), $directState->getCooldownUntil());
        $this->assertSame(1, $directState->getFailCount());
        $this->assertSame(1, $directState->getConsecutiveFailures());
        $this->assertSame(1, $directState->getBlockCount());

        $this->assertCount(1, $attempts);
        $this->assertSame('203.0.113.20:8080', $attempts[0]->getProxyHost());
        $this->assertSame(ProxyTarget::WILLHABEN_IMAGE, $attempts[0]->getTarget());
        $this->assertSame(ProxyOutcome::SUCCESS, $attempts[0]->getOutcome());
    }

    public function testImageFreeAttemptsAreBoundedToThreeDistinctProxies(): void
    {
        $directState = $this->directState()
            ->setState(ProxyHealth::COOLING)
            ->setCooldownUntil($this->now->modify('+600 seconds'));
        $freeStates = [];
        for ($i = 1; $i <= 4; $i++) {
            $freeStates[] = $this->proxyState('203.0.113.'.$i.':8080');
        }
        $attempts = [];
        $history = [];

        $this->mockClient(array_fill(0, 4, new Response(403, [], 'blocked')), $history);
        $mock = $this->lastMock;
        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $this->attemptRepository($attempts),
            null,
            $this->lastStack,
        );

        $scraper->fetchImage($this->listingWithImage('missing.jpg'));

        $this->assertCount(3, $history);
        $this->assertSame(1, $mock->count());
        $this->assertFileDoesNotExist($this->projectDir.'/public/willhaben_images/missing.jpg');
        $this->assertCount(3, $attempts);
        $hosts = array_map(static fn (ProxyAttempt $attempt): ?string => $attempt->getProxyHost(), $attempts);
        $this->assertCount(3, array_unique($hosts));
        foreach ($attempts as $attempt) {
            $this->assertSame(ProxyTarget::WILLHABEN_IMAGE, $attempt->getTarget());
            $this->assertSame(ProxyOutcome::BLOCKED, $attempt->getOutcome());
        }
    }

    public function testImageWithNoProxyAvailableFailsGracefully(): void
    {
        $directState = $this->directState()
            ->setState(ProxyHealth::COOLING)
            ->setCooldownUntil($this->now->modify('+600 seconds'));
        $freeStates = [];
        $attempts = [];
        $history = [];
        $this->mockClient([], $history);
        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $this->attemptRepository($attempts),
            null,
            $this->lastStack,
        );

        $scraper->fetchImage($this->listingWithImage('unavailable.jpg'));

        $this->assertSame([], $history);
        $this->assertSame([], $attempts);
        $this->assertFileDoesNotExist($this->projectDir.'/public/willhaben_images/unavailable.jpg');
    }

    private ?MockHandler $lastMock = null;
    private ?HandlerStack $lastStack = null;

    /**
     * @param ProxyState[] $freeStates
     */
    private function stateRepository(array &$freeStates, ?ProxyState &$directState): ProxyStateRepository
    {
        $repository = $this->createStub(ProxyStateRepository::class);
        $repository->method('findFreeForRouting')->willReturnCallback(
            static function () use (&$freeStates): array {
                return $freeStates;
            },
        );
        $repository->method('findDirectState')->willReturnCallback(
            static function () use (&$directState): ?ProxyState {
                return $directState;
            },
        );
        $repository->method('save')->willReturnCallback(
            static function (ProxyState $state, bool $flush = false) use (&$directState): void {
                if ($state->getProxyUrl() === ProxyState::DIRECT_KEY) {
                    $directState = $state;
                }
            },
        );

        return $repository;
    }

    /**
     * @param ProxyAttempt[] $attempts
     */
    private function attemptRepository(array &$attempts): ProxyAttemptRepository
    {
        $repository = $this->createStub(ProxyAttemptRepository::class);
        $repository->method('save')->willReturnCallback(
            static function (ProxyAttempt $attempt, bool $flush = false) use (&$attempts): void {
                $attempts[] = $attempt;
            },
        );

        return $repository;
    }

    /**
     * @param Response[] $responses
     * @param array<int, array<string, mixed>> $history
     */
    private function mockClient(array $responses, array &$history): Client
    {
        $mock = new MockHandler($responses);
        $this->lastMock = $mock;
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $this->lastStack = $stack;

        return new Client(['handler' => $stack]);
    }

    private function createScraper(
        ProxyStateRepository $states,
        ProxyAttemptRepository $attempts,
        ?Client $searchClient,
        ?HandlerStack $imageStack,
    ): WillhabenScraper {
        $scraper = new class(
            $this->createStub(EntityManagerInterface::class),
            new ProxySelector(new FixedRandomSource([0.5])),
            new ProxyStateUpdater(new CooldownCalculator(new FixedRandomSource([0.5]))),
            new ProxyOutcomeClassifier(),
            $states,
            $attempts,
            $this->createStub(MessageBusInterface::class),
            $this->createStub(LoggerInterface::class),
            new FixedClock($this->now),
            new FixedRandomSource([0.5]),
            $this->kernel(),
        ) extends WillhabenScraper {
            public ?Client $searchClient = null;
            public ?HandlerStack $imageStack = null;
            public array $pauses = [];

            protected function createSearchClient(): Client
            {
                return $this->searchClient ?? new Client();
            }

            protected function setupClient(array $customOptions = []): Client
            {
                if ($this->imageStack !== null) {
                    return new Client(['handler' => $this->imageStack, ...$customOptions]);
                }

                return parent::setupClient($customOptions);
            }

            protected function pause(int $seconds): void
            {
                $this->pauses[] = $seconds;
            }
        };
        $scraper->searchClient = $searchClient;
        $scraper->imageStack = $imageStack;

        return $scraper;
    }

    private function proxyState(string $url): ProxyState
    {
        return (new ProxyState())
            ->setProxyUrl($url)
            ->setTier(ProxyTier::FREE)
            ->setState(ProxyHealth::HEALTHY);
    }

    private function directState(): ProxyState
    {
        return (new ProxyState())
            ->setProxyUrl(ProxyState::DIRECT_KEY)
            ->setTier(ProxyTier::FREE)
            ->setSource(ProxyState::DIRECT_SOURCE);
    }

    private function listingWithImage(string $imagePath): Listing
    {
        return Listing::fromJson([
            'id' => 123,
            'description' => 'Test listing',
            'attributes' => [
                'attribute' => [
                    ['name' => 'ALL_IMAGE_URLS', 'values' => [$imagePath]],
                ],
            ],
        ]);
    }

    private function searchHtml(): string
    {
        $json = json_encode([
            'props' => [
                'pageProps' => [
                    'searchResult' => [
                        'pageRequested' => 1,
                        'rowsRequested' => 200,
                        'rowsFound' => 0,
                        'rowsReturned' => 0,
                        'advertSummaryList' => ['advertSummary' => []],
                    ],
                ],
            ],
        ]);

        return '<html><script id="__NEXT_DATA__" type="application/json">'.$json.'</script></html>';
    }

    private function kernel(): Kernel
    {
        $kernel = $this->createStub(Kernel::class);
        $kernel->method('getProjectDir')->willReturn($this->projectDir);

        return $kernel;
    }
}
