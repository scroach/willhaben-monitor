<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Enum\ProxyTarget;
use App\Proxy\PremiumBudget;
use App\Proxy\PremiumBudgetStatus;
use PHPUnit\Framework\TestCase;

final class PremiumBudgetTest extends TestCase
{
    public function testDefaultConstantsUseDecimalGb(): void
    {
        $this->assertSame(1_000_000_000, PremiumBudget::BYTES_PER_GB);
        $this->assertSame(450_000_000, PremiumBudget::DEFAULT_MONTHLY_CAP_BYTES);
        $this->assertSame(360_000_000, (int) (PremiumBudget::DEFAULT_MONTHLY_CAP_BYTES * PremiumBudget::DEFAULT_WARNING_THRESHOLD_RATIO));
    }

    public function testCanSpendAllowsExactTotalCapAndRefusesAbove(): void
    {
        $budget = new PremiumBudget(450_000_000, 0.8, 1.0, 0.0);

        $this->assertTrue($budget->canSpend(ProxyTarget::WILLHABEN_SEARCH, 0, 450_000_000, 0));
        $this->assertFalse($budget->canSpend(ProxyTarget::WILLHABEN_SEARCH, 0, 450_000_001, 0));
        $this->assertFalse($budget->canSpend(ProxyTarget::WILLHABEN_SEARCH, 400_000_000, 50_000_001, 0));
    }

    public function testStatusBoundaries(): void
    {
        $budget = new PremiumBudget();

        $this->assertSame(PremiumBudgetStatus::OK, $budget->status(359_999_999));
        $this->assertSame(PremiumBudgetStatus::WARNING, $budget->status(360_000_000));
        $this->assertSame(PremiumBudgetStatus::WARNING, $budget->status(449_999_999));
        $this->assertSame(PremiumBudgetStatus::EXHAUSTED, $budget->status(450_000_000));
    }

    public function testReserveShareEnforcedForSearchAndImages(): void
    {
        $budget = new PremiumBudget();

        $this->assertSame(270_000_000, $budget->shareBytesFor(ProxyTarget::WILLHABEN_SEARCH));
        $this->assertSame(270_000_000, $budget->shareBytesFor(ProxyTarget::IMMOSCOUT_SEARCH));
        $this->assertSame(180_000_000, $budget->shareBytesFor(ProxyTarget::WILLHABEN_IMAGE));
        $this->assertSame(180_000_000, $budget->shareBytesFor(ProxyTarget::IMMOSCOUT_IMAGE));
        $this->assertSame(0, $budget->shareBytesFor(ProxyTarget::NEUTRAL));

        $this->assertTrue($budget->canSpend(ProxyTarget::WILLHABEN_SEARCH, 0, 270_000_000));
        $this->assertFalse($budget->canSpend(ProxyTarget::WILLHABEN_SEARCH, 0, 270_000_001));
        $this->assertTrue($budget->canSpend(ProxyTarget::WILLHABEN_IMAGE, 0, 180_000_000));
        $this->assertFalse($budget->canSpend(ProxyTarget::WILLHABEN_IMAGE, 0, 180_000_001));
    }

    public function testPerTargetUsageCanBeProvided(): void
    {
        $budget = new PremiumBudget();

        $this->assertTrue($budget->canSpend(ProxyTarget::WILLHABEN_SEARCH, 400_000_000, 10_000_000, 0));
        $this->assertFalse($budget->canSpend(ProxyTarget::WILLHABEN_SEARCH, 400_000_000, 50_000_001, 0));
    }

    public function testReserveSplitIsConfigurable(): void
    {
        $budget = new PremiumBudget(100_000_000, 0.8, 0.7, 0.3);

        $this->assertSame(70_000_000, $budget->shareBytesFor(ProxyTarget::WILLHABEN_SEARCH));
        $this->assertSame(30_000_000, $budget->shareBytesFor(ProxyTarget::WILLHABEN_IMAGE));
        $this->assertSame(0.7, $budget->getSearchShare());
        $this->assertSame(0.3, $budget->getImageShare());
    }

    public function testInvalidSharesThrow(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PremiumBudget(450_000_000, 0.8, 0.7, 0.4);
    }
}
