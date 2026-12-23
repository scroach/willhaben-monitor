<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Listing;
use App\Entity\PremiumProxy;
use App\Entity\PremiumUsage;
use App\Entity\ProxyAttempt;
use App\Entity\ProxyState;
use App\Enum\ProxyHealth;
use App\Enum\ProxyOutcome;
use App\Enum\ProxyTarget;
use App\Enum\ProxyTier;
use App\Kernel;
use App\Proxy\CooldownCalculator;
use App\Proxy\PremiumBudget;
use App\Proxy\PremiumBudgetGuard;
use App\Proxy\PremiumProxySelector;
use App\Proxy\ProxyOutcomeClassifier;
use App\Proxy\ProxySelector;
use App\Proxy\ProxyStateUpdater;
use App\Repository\PremiumProxyRepository;
use App\Repository\PremiumUsageRepository;
use App\Repository\ProxyAttemptRepository;
use App\Repository\ProxyStateRepository;
use App\Service\SecretBox;
use App\Tests\Proxy\CapturingLogger;
use App\Tests\Proxy\FixedClock;
use App\Tests\Proxy\FixedRandomSource;
use App\WillhabenScraper;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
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

    private const PREMIUM_KEY = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

    public function testSearchUsesPremiumOnceAfterFreeExhaustionAndRecordsBytes(): void
    {
        $freeStates = [];
        for ($i = 1; $i <= 5; $i++) {
            $freeStates[] = $this->proxyState('203.0.113.'.$i.':8080');
        }
        $directState = null;
        $attempts = [];
        $history = [];
        $html = $this->searchHtml();

        $responses = array_fill(0, 5, new Response(403, [], 'IP address is blocked'));
        $responses[] = new Response(200, [], $html);
        $this->mockClient($responses, $history, 4321);

        $box = new SecretBox(self::PREMIUM_KEY);
        $plainUrl = 'http://user:sup3rsecret@premium.example.com:8080';
        $proxy = (new PremiumProxy())
            ->setHostPort('premium.example.com:8080')
            ->setEncryptedUrl($box->encrypt($plainUrl))
            ->setEnabled(true);
        $selector = new PremiumProxySelector(
            $this->premiumProxyRepository([$proxy]),
            $box,
            new FixedRandomSource([0.0]),
            true,
        );

        $attemptRepo = $this->attemptRepository($attempts);
        $savedUsages = new \ArrayObject();
        $usageRepo = $this->usageRepository([], $savedUsages);
        $logger = new CapturingLogger();
        $guard = new PremiumBudgetGuard(
            new PremiumBudget(),
            $usageRepo,
            $attemptRepo,
            new FixedClock($this->now),
            $logger,
        );

        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $attemptRepo,
            $this->lastClient,
            null,
            $selector,
            $guard,
            $logger,
        );

        $result = $scraper->doSearchRequest(self::SEARCH_URL, 1);

        $this->assertSame(1, $result->getCurrentPage());
        $this->assertCount(6, $history);
        $this->assertSame($plainUrl, $history[5]['options']['proxy']);
        $this->assertCount(6, $attempts);
        foreach ($attempts as $attempt) {
            $this->assertSame(4321, $attempt->getBytes());
        }
        $lastAttempt = $attempts[5];
        $this->assertSame('premium.example.com:8080', $lastAttempt->getProxyHost());
        $this->assertSame(ProxyTarget::WILLHABEN_SEARCH, $lastAttempt->getTarget());
        $this->assertSame(ProxyOutcome::SUCCESS, $lastAttempt->getOutcome());

        $this->assertCount(1, $savedUsages);
        $usage = $savedUsages[0];
        $this->assertSame(ProxyTarget::WILLHABEN_SEARCH, $usage->getTarget());
        $this->assertSame(4321, $usage->getBytes());
        $this->assertSame('premium.example.com:8080', $usage->getProxyHost());
        $this->assertFalse($logger->contains('sup3rsecret'));
        $this->assertFalse($logger->contains($plainUrl));
    }

    public function testSearchSkipsPremiumWhenBudgetRefused(): void
    {
        $freeStates = [];
        for ($i = 1; $i <= 5; $i++) {
            $freeStates[] = $this->proxyState('203.0.113.'.$i.':8080');
        }
        $directState = null;
        $attempts = [];
        $history = [];
        $this->mockClient(array_fill(0, 5, new Response(403, [], 'blocked')), $history);

        $box = new SecretBox(self::PREMIUM_KEY);
        $proxy = (new PremiumProxy())
            ->setHostPort('premium.example.com:8080')
            ->setEncryptedUrl($box->encrypt('http://user:secret@premium.example.com:8080'))
            ->setEnabled(true);
        $selector = new PremiumProxySelector(
            $this->premiumProxyRepository([$proxy]),
            $box,
            new FixedRandomSource([0.0]),
            true,
        );

        $attemptRepo = $this->attemptRepository($attempts);
        $savedUsages = new \ArrayObject();
        $usageRepo = $this->usageRepository([ProxyTarget::WILLHABEN_SEARCH->value => 270_000_000], $savedUsages);
        $guard = new PremiumBudgetGuard(
            new PremiumBudget(),
            $usageRepo,
            $attemptRepo,
            new FixedClock($this->now),
            new CapturingLogger(),
        );

        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $attemptRepo,
            $this->lastClient,
            null,
            $selector,
            $guard,
        );

        try {
            $scraper->doSearchRequest(self::SEARCH_URL, 1);
            $this->fail('Expected RuntimeException after free attempts were exhausted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('after 5 proxy attempts', $exception->getMessage());
        }

        $this->assertCount(5, $history);
        $this->assertCount(5, $attempts);
        $this->assertCount(0, $savedUsages);
        foreach ($history as $transaction) {
            $this->assertStringNotContainsString('premium.example.com', (string) $transaction['options']['proxy']);
        }
    }

    public function testPremiumKillSwitchSkipsWithoutProxyOrBudgetQueries(): void
    {
        $freeStates = [];
        for ($i = 1; $i <= 5; $i++) {
            $freeStates[] = $this->proxyState('203.0.113.'.$i.':8080');
        }
        $directState = null;
        $attempts = [];
        $history = [];
        $this->mockClient(array_fill(0, 5, new Response(403, [], 'blocked')), $history);

        $proxyRepository = $this->createMock(PremiumProxyRepository::class);
        $proxyRepository->expects($this->never())->method('findEnabled');
        $usageRepository = $this->createMock(PremiumUsageRepository::class);
        $usageRepository->expects($this->never())->method('sumBytesByTargetSince');
        $usageRepository->expects($this->never())->method('save');

        $selector = new PremiumProxySelector(
            $proxyRepository,
            new SecretBox(self::PREMIUM_KEY),
            new FixedRandomSource([0.0]),
            false,
        );
        $attemptRepo = $this->attemptRepository($attempts);
        $guard = new PremiumBudgetGuard(
            new PremiumBudget(),
            $usageRepository,
            $attemptRepo,
            new FixedClock($this->now),
            new CapturingLogger(),
        );

        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $attemptRepo,
            $this->lastClient,
            null,
            $selector,
            $guard,
        );

        $this->expectException(\RuntimeException::class);
        try {
            $scraper->doSearchRequest(self::SEARCH_URL, 1);
        } finally {
            $this->assertCount(5, $history);
            $this->assertCount(5, $attempts);
        }
    }

    public function testDecryptedPremiumUrlNeverLeaksIntoExceptionOrLogs(): void
    {
        $freeStates = [];
        for ($i = 1; $i <= 5; $i++) {
            $freeStates[] = $this->proxyState('203.0.113.'.$i.':8080');
        }
        $directState = null;
        $attempts = [];
        $history = [];
        $plainUrl = 'http://user:sup3rsecret@premium.example.com:8080';
        $responses = array_fill(0, 5, new Response(403, [], 'blocked'));
        $responses[] = new ConnectException(
            'Failed to connect using proxy '.$plainUrl,
            new Request('GET', self::SEARCH_URL),
        );
        $this->mockClient($responses, $history);

        $box = new SecretBox(self::PREMIUM_KEY);
        $proxy = (new PremiumProxy())
            ->setHostPort('premium.example.com:8080')
            ->setEncryptedUrl($box->encrypt($plainUrl))
            ->setEnabled(true);
        $selector = new PremiumProxySelector(
            $this->premiumProxyRepository([$proxy]),
            $box,
            new FixedRandomSource([0.0]),
            true,
        );
        $attemptRepo = $this->attemptRepository($attempts);
        $savedUsages = new \ArrayObject();
        $guard = new PremiumBudgetGuard(
            new PremiumBudget(),
            $this->usageRepository([], $savedUsages),
            $attemptRepo,
            new FixedClock($this->now),
            new CapturingLogger(),
        );
        $logger = new CapturingLogger();

        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $attemptRepo,
            $this->lastClient,
            null,
            $selector,
            $guard,
            $logger,
        );

        try {
            $scraper->doSearchRequest(self::SEARCH_URL, 1);
            $this->fail('Expected RuntimeException when the premium request also fails.');
        } catch (\RuntimeException $exception) {
            $this->assertStringNotContainsString('sup3rsecret', $exception->getMessage());
            $this->assertStringNotContainsString($plainUrl, $exception->getMessage());
        }

        $this->assertFalse($logger->contains('sup3rsecret'));
        $this->assertFalse($logger->contains($plainUrl));
        $this->assertCount(1, $savedUsages);

        $debugFiles = glob($this->projectDir.'/var/debug/request_*.log') ?: [];
        foreach ($debugFiles as $debugFile) {
            $content = (string) file_get_contents($debugFile);
            $this->assertStringNotContainsString('sup3rsecret', $content);
            $this->assertStringNotContainsString($plainUrl, $content);
        }
    }

    public function testImageFallsBackToPremiumAfterFreeExhaustionAndRecordsUsage(): void
    {
        $directState = $this->directState()
            ->setState(ProxyHealth::COOLING)
            ->setCooldownUntil($this->now->modify('+600 seconds'));
        $freeStates = [
            $this->proxyState('203.0.113.1:8080'),
            $this->proxyState('203.0.113.2:8080'),
            $this->proxyState('203.0.113.3:8080'),
        ];
        $attempts = [];
        $history = [];
        $imageBody = "\xFF\xD8\xFF\xE0premium-jpeg";

        $responses = array_fill(0, 3, new Response(403, [], 'blocked'));
        $responses[] = new Response(200, ['Content-Type' => 'image/jpeg'], $imageBody);
        $this->mockClient($responses, $history);

        $box = new SecretBox(self::PREMIUM_KEY);
        $plainUrl = 'http://user:sup3rsecret@premium.example.com:8080';
        $proxy = (new PremiumProxy())
            ->setHostPort('premium.example.com:8080')
            ->setEncryptedUrl($box->encrypt($plainUrl))
            ->setEnabled(true);
        $selector = new PremiumProxySelector(
            $this->premiumProxyRepository([$proxy]),
            $box,
            new FixedRandomSource([0.0]),
            true,
        );
        $attemptRepo = $this->attemptRepository($attempts);
        $savedUsages = new \ArrayObject();
        $guard = new PremiumBudgetGuard(
            new PremiumBudget(),
            $this->usageRepository([], $savedUsages),
            $attemptRepo,
            new FixedClock($this->now),
            new CapturingLogger(),
        );
        $logger = new CapturingLogger();

        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $attemptRepo,
            null,
            $this->lastStack,
            $selector,
            $guard,
            $logger,
        );

        $scraper->fetchImage($this->listingWithImage('premium.jpg'));

        $this->assertFileExists($this->projectDir.'/public/willhaben_images/premium.jpg');
        $this->assertCount(4, $history);
        $this->assertSame($plainUrl, $history[3]['options']['proxy']);
        $this->assertCount(4, $attempts);
        $lastAttempt = $attempts[3];
        $this->assertSame('premium.example.com:8080', $lastAttempt->getProxyHost());
        $this->assertSame(ProxyTarget::WILLHABEN_IMAGE, $lastAttempt->getTarget());
        $this->assertSame(ProxyOutcome::SUCCESS, $lastAttempt->getOutcome());
        $this->assertSame(strlen($imageBody), $lastAttempt->getBytes());

        $this->assertCount(1, $savedUsages);
        $usage = $savedUsages[0];
        $this->assertSame(ProxyTarget::WILLHABEN_IMAGE, $usage->getTarget());
        $this->assertSame(strlen($imageBody), $usage->getBytes());
        $this->assertSame('premium.example.com:8080', $usage->getProxyHost());
        $this->assertFalse($logger->contains('sup3rsecret'));
    }

    public function testImageSkipsPremiumWhenImageShareIsExhausted(): void
    {
        $directState = $this->directState()
            ->setState(ProxyHealth::COOLING)
            ->setCooldownUntil($this->now->modify('+600 seconds'));
        $freeStates = [
            $this->proxyState('203.0.113.1:8080'),
            $this->proxyState('203.0.113.2:8080'),
            $this->proxyState('203.0.113.3:8080'),
        ];
        $attempts = [];
        $history = [];
        $this->mockClient(array_fill(0, 3, new Response(403, [], 'blocked')), $history);

        $box = new SecretBox(self::PREMIUM_KEY);
        $proxy = (new PremiumProxy())
            ->setHostPort('premium.example.com:8080')
            ->setEncryptedUrl($box->encrypt('http://user:secret@premium.example.com:8080'))
            ->setEnabled(true);
        $selector = new PremiumProxySelector(
            $this->premiumProxyRepository([$proxy]),
            $box,
            new FixedRandomSource([0.0]),
            true,
        );
        $attemptRepo = $this->attemptRepository($attempts);
        $savedUsages = new \ArrayObject();
        $guard = new PremiumBudgetGuard(
            new PremiumBudget(),
            $this->usageRepository([ProxyTarget::WILLHABEN_IMAGE->value => 180_000_000], $savedUsages),
            $attemptRepo,
            new FixedClock($this->now),
            new CapturingLogger(),
        );

        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $attemptRepo,
            null,
            $this->lastStack,
            $selector,
            $guard,
        );

        $scraper->fetchImage($this->listingWithImage('over-share.jpg'));

        $this->assertCount(3, $history);
        $this->assertCount(3, $attempts);
        $this->assertCount(0, $savedUsages);
        $this->assertFileDoesNotExist($this->projectDir.'/public/willhaben_images/over-share.jpg');
    }

    public function testImageContentLengthOverRemainingShareAbortsBeforeSaving(): void
    {
        $directState = $this->directState()
            ->setState(ProxyHealth::COOLING)
            ->setCooldownUntil($this->now->modify('+600 seconds'));
        $freeStates = [
            $this->proxyState('203.0.113.1:8080'),
            $this->proxyState('203.0.113.2:8080'),
            $this->proxyState('203.0.113.3:8080'),
        ];
        $attempts = [];
        $history = [];
        $responses = array_fill(0, 3, new Response(403, [], 'blocked'));
        $responses[] = new Response(
            200,
            ['Content-Type' => 'image/jpeg', 'Content-Length' => '500000'],
            'tiny',
        );
        $this->mockClient($responses, $history);

        $box = new SecretBox(self::PREMIUM_KEY);
        $proxy = (new PremiumProxy())
            ->setHostPort('premium.example.com:8080')
            ->setEncryptedUrl($box->encrypt('http://user:secret@premium.example.com:8080'))
            ->setEnabled(true);
        $selector = new PremiumProxySelector(
            $this->premiumProxyRepository([$proxy]),
            $box,
            new FixedRandomSource([0.0]),
            true,
        );
        // Image share is 40% of 1_000_000 = 400_000; recent estimate 100_000 fits,
        // but the response Content-Length of 500_000 must abort the download.
        $attemptRepo = $this->attemptRepository($attempts, [100_000]);
        $savedUsages = new \ArrayObject();
        $guard = new PremiumBudgetGuard(
            new PremiumBudget(1_000_000, 0.8, 0.6, 0.4),
            $this->usageRepository([], $savedUsages),
            $attemptRepo,
            new FixedClock($this->now),
            new CapturingLogger(),
        );

        $scraper = $this->createScraper(
            $this->stateRepository($freeStates, $directState),
            $attemptRepo,
            null,
            $this->lastStack,
            $selector,
            $guard,
        );

        $scraper->fetchImage($this->listingWithImage('too-large.jpg'));

        $this->assertCount(4, $history);
        $this->assertCount(4, $attempts);
        $this->assertSame(ProxyOutcome::TARGET_ERROR, $attempts[3]->getOutcome());
        $this->assertSame(ProxyTarget::WILLHABEN_IMAGE, $attempts[3]->getTarget());
        $this->assertCount(1, $savedUsages);
        $this->assertSame(ProxyTarget::WILLHABEN_IMAGE, $savedUsages[0]->getTarget());
        $this->assertFileDoesNotExist($this->projectDir.'/public/willhaben_images/too-large.jpg');
    }

    /**
     * @param PremiumProxy[] $proxies
     */
    private function premiumProxyRepository(array $proxies): PremiumProxyRepository
    {
        $repository = $this->createStub(PremiumProxyRepository::class);
        $repository->method('findEnabled')->willReturn($proxies);

        return $repository;
    }

    /**
     * @param array<string, int> $usageByTarget
     */
    private function usageRepository(array $usageByTarget, \ArrayObject $saved): PremiumUsageRepository
    {
        $repository = $this->createStub(PremiumUsageRepository::class);
        $repository->method('sumBytesByTargetSince')->willReturn($usageByTarget);
        $repository->method('save')->willReturnCallback(
            static function (PremiumUsage $usage, bool $flush = false) use ($saved): void {
                $saved->append($usage);
            },
        );

        return $repository;
    }

    private ?MockHandler $lastMock = null;
    private ?HandlerStack $lastStack = null;
    private ?Client $lastClient = null;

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
    private function attemptRepository(array &$attempts, array $recentBytes = []): ProxyAttemptRepository
    {
        $repository = $this->createStub(ProxyAttemptRepository::class);
        $repository->method('save')->willReturnCallback(
            static function (ProxyAttempt $attempt, bool $flush = false) use (&$attempts): void {
                $attempts[] = $attempt;
            },
        );
        $repository->method('findRecentSuccessfulBytes')->willReturn($recentBytes);

        return $repository;
    }

    /**
     * @param array<int, array<string, mixed>> $history
     */
    private function mockClient(array $responses, array &$history, ?int $forcedSizeDownload = null): Client
    {
        $mock = new MockHandler($responses);
        $this->lastMock = $mock;
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        if ($forcedSizeDownload !== null) {
            $stack->push(static function (callable $handler) use ($forcedSizeDownload): callable {
                return static function ($request, array $options) use ($handler, $forcedSizeDownload) {
                    $inner = $options['on_stats'] ?? null;
                    $options['on_stats'] = static function (TransferStats $stats) use ($inner, $forcedSizeDownload): void {
                        if ($inner !== null) {
                            $inner(new TransferStats(
                                $stats->getRequest(),
                                $stats->getResponse(),
                                $stats->getTransferTime(),
                                $stats->getHandlerErrorData(),
                                ['size_download' => $forcedSizeDownload, 'size_upload' => 0],
                            ));
                        }
                    };

                    return $handler($request, $options);
                };
            });
        }
        $this->lastStack = $stack;
        $this->lastClient = new Client(['handler' => $stack]);

        return $this->lastClient;
    }

    private function createScraper(
        ProxyStateRepository $states,
        ProxyAttemptRepository $attempts,
        ?Client $searchClient,
        ?HandlerStack $imageStack,
        ?PremiumProxySelector $premiumSelector = null,
        ?PremiumBudgetGuard $premiumGuard = null,
        ?LoggerInterface $logger = null,
    ): WillhabenScraper {
        $premiumSelector ??= new PremiumProxySelector(
            $this->createStub(PremiumProxyRepository::class),
            new SecretBox(base64_encode(str_repeat("\0", 32))),
            new FixedRandomSource([0.5]),
            false,
        );
        $premiumGuard ??= new PremiumBudgetGuard(
            new PremiumBudget(),
            $this->createStub(PremiumUsageRepository::class),
            $attempts,
            new FixedClock($this->now),
            $this->createStub(LoggerInterface::class),
        );

        $scraper = new class(
            $this->createStub(EntityManagerInterface::class),
            new ProxySelector(new FixedRandomSource([0.5])),
            new ProxyStateUpdater(new CooldownCalculator(new FixedRandomSource([0.5]))),
            new ProxyOutcomeClassifier(),
            $states,
            $attempts,
            $this->createStub(MessageBusInterface::class),
            $logger ?? $this->createStub(LoggerInterface::class),
            new FixedClock($this->now),
            new FixedRandomSource([0.5]),
            $premiumSelector,
            $premiumGuard,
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
