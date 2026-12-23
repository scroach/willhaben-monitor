<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Entity\PremiumUsage;
use App\Enum\ProxyTarget;
use App\Proxy\PremiumBudget;
use App\Proxy\PremiumBudgetGuard;
use App\Proxy\PremiumBudgetStatus;
use App\Repository\PremiumUsageRepository;
use App\Repository\ProxyAttemptRepository;
use PHPUnit\Framework\TestCase;

final class PremiumBudgetGuardTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-23 12:00:00', new \DateTimeZone('UTC'));
    }

    public function testUnderCapIsAllowed(): void
    {
        [$guard, , $saved] = $this->guard([ProxyTarget::WILLHABEN_SEARCH->value => 10_000_000]);

        $this->assertTrue($guard->canSpend(ProxyTarget::WILLHABEN_SEARCH));
        $this->assertCount(0, $saved);
    }

    public function testExactTotalCapIsAllowedAndAboveCapIsRefused(): void
    {
        $budget = new PremiumBudget(450_000_000, 0.8, 1.0, 0.0);

        [$guardAtCap, , $saved] = $this->guard(
            [ProxyTarget::WILLHABEN_SEARCH->value => 449_700_000],
            [],
            $budget,
        );
        $this->assertTrue($guardAtCap->canSpend(ProxyTarget::WILLHABEN_SEARCH));

        $logger = new CapturingLogger();
        [$guardOverCap] = $this->guard(
            [ProxyTarget::WILLHABEN_SEARCH->value => 449_700_001],
            [],
            $budget,
            $logger,
        );
        $this->assertFalse($guardOverCap->canSpend(ProxyTarget::WILLHABEN_SEARCH));
        $this->assertFalse($guardOverCap->canSpend(ProxyTarget::WILLHABEN_SEARCH));
        $refusals = array_filter(
            $logger->messages(),
            static fn (string $message): bool => str_contains($message, 'traffic refused'),
        );
        $this->assertCount(1, $refusals);
    }

    public function testExhaustedCapRefusesAndLogsOnce(): void
    {
        $budget = new PremiumBudget(450_000_000, 0.8, 1.0, 0.0);
        $logger = new CapturingLogger();
        [$guard] = $this->guard(
            [ProxyTarget::WILLHABEN_SEARCH->value => 450_000_000],
            [],
            $budget,
            $logger,
        );

        $this->assertFalse($guard->canSpend(ProxyTarget::WILLHABEN_SEARCH));
        $this->assertFalse($guard->canSpend(ProxyTarget::WILLHABEN_SEARCH));
        $refusals = array_filter(
            $logger->messages(),
            static fn (string $message): bool => str_contains($message, 'budget exhausted'),
        );
        $this->assertCount(1, $refusals);
        $this->assertSame(PremiumBudgetStatus::EXHAUSTED, $guard->statusThisMonth());
    }

    public function testWarningThresholdLogsWarningOnceAndStillAllows(): void
    {
        $logger = new CapturingLogger();
        [$guard] = $this->guard(
            [
                ProxyTarget::WILLHABEN_SEARCH->value => 200_000_000,
                ProxyTarget::WILLHABEN_IMAGE->value => 160_000_000,
            ],
            [],
            new PremiumBudget(),
            $logger,
        );

        $this->assertSame(PremiumBudgetStatus::WARNING, $guard->statusThisMonth());
        $this->assertTrue($guard->canSpend(ProxyTarget::WILLHABEN_IMAGE));
        $this->assertTrue($guard->canSpend(ProxyTarget::WILLHABEN_IMAGE));
        $warnings = array_filter(
            $logger->messages(),
            static fn (string $message): bool => str_contains($message, 'budget warning'),
        );
        $this->assertCount(1, $warnings);
    }

    public function testExhaustedSearchShareRefusesSearchButAllowsImageWithRoom(): void
    {
        [$guard] = $this->guard([ProxyTarget::WILLHABEN_SEARCH->value => 270_000_000]);

        $this->assertFalse($guard->canSpend(ProxyTarget::WILLHABEN_SEARCH));
        $this->assertTrue($guard->canSpend(ProxyTarget::WILLHABEN_IMAGE));
    }

    public function testEstimateFallsBackToDefaultsWithoutHistory(): void
    {
        [$guard] = $this->guard([]);

        $this->assertSame(300_000, $guard->estimateBytes(ProxyTarget::WILLHABEN_SEARCH));
        $this->assertSame(500_000, $guard->estimateBytes(ProxyTarget::WILLHABEN_IMAGE));
    }

    public function testEstimateUsesMedianOfRecentSuccessfulBytes(): void
    {
        [$guardOdd, $attemptRepo] = $this->guard([], [1000, 3000, 2000]);
        $this->assertSame(2000, $guardOdd->estimateBytes(ProxyTarget::WILLHABEN_SEARCH));

        [$guardEven] = $this->guard([], [100, 200]);
        $this->assertSame(150, $guardEven->estimateBytes(ProxyTarget::WILLHABEN_IMAGE));
    }

    public function testMonthStartUsesEuropeViennaCalendarBoundaryInUtc(): void
    {
        $capturedFrom = null;
        $usageRepo = $this->createStub(PremiumUsageRepository::class);
        $usageRepo->method('sumBytesByTargetSince')->willReturnCallback(
            static function (\DateTimeImmutable $from) use (&$capturedFrom): array {
                $capturedFrom = $from;

                return [];
            },
        );
        $guard = new PremiumBudgetGuard(
            new PremiumBudget(),
            $usageRepo,
            $this->createStub(ProxyAttemptRepository::class),
            new FixedClock($this->now),
            new CapturingLogger(),
        );

        $guard->totalUsageThisMonth();

        $this->assertNotNull($capturedFrom);
        $this->assertEquals(
            new \DateTimeImmutable('2026-11-30 23:00:00', new \DateTimeZone('UTC')),
            $capturedFrom,
        );
    }

    public function testRecordUsagePersistsEntity(): void
    {
        [$guard, , $saved] = $this->guard([]);
        $at = new \DateTimeImmutable('2026-12-23 12:34:56', new \DateTimeZone('UTC'));

        $guard->recordUsage(ProxyTarget::WILLHABEN_IMAGE, 123_456, 'premium.example.com:8080', $at);

        $this->assertCount(1, $saved);
        $usage = $saved[0];
        $this->assertInstanceOf(PremiumUsage::class, $usage);
        $this->assertSame(ProxyTarget::WILLHABEN_IMAGE, $usage->getTarget());
        $this->assertSame(123_456, $usage->getBytes());
        $this->assertSame('premium.example.com:8080', $usage->getProxyHost());
        $this->assertSame($at, $usage->getCreatedAt());
    }

    /**
     * @param array<string, int> $usage
     * @param int[]              $recentBytes
     */
    private function guard(
        array $usage,
        array $recentBytes = [],
        ?PremiumBudget $budget = null,
        ?CapturingLogger $logger = null,
    ): array {
        $saved = new \ArrayObject();
        $usageRepo = $this->createStub(PremiumUsageRepository::class);
        $usageRepo->method('sumBytesByTargetSince')->willReturn($usage);
        $usageRepo->method('save')->willReturnCallback(
            static function (PremiumUsage $entity, bool $flush = false) use ($saved): void {
                $saved->append($entity);
            },
        );

        $attemptRepo = $this->createStub(ProxyAttemptRepository::class);
        $attemptRepo->method('findRecentSuccessfulBytes')->willReturn($recentBytes);

        $guard = new PremiumBudgetGuard(
            $budget ?? new PremiumBudget(),
            $usageRepo,
            $attemptRepo,
            new FixedClock($this->now),
            $logger ?? new CapturingLogger(),
        );

        return [$guard, $attemptRepo, $saved];
    }
}
