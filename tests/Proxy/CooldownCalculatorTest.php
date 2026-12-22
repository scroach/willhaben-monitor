<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Proxy\CooldownCalculator;
use App\Proxy\FailureKind;
use PHPUnit\Framework\TestCase;

final class CooldownCalculatorTest extends TestCase
{
    public function testNetworkBaseAndExponentialDoubling(): void
    {
        $calculator = new CooldownCalculator(new FixedRandomSource([0.5]));

        $this->assertSame(600, $calculator->cooldownSeconds(1, FailureKind::NETWORK));
        $this->assertSame(1200, $calculator->cooldownSeconds(2, FailureKind::NETWORK));
        $this->assertSame(2400, $calculator->cooldownSeconds(3, FailureKind::NETWORK));
        $this->assertSame(4800, $calculator->cooldownSeconds(4, FailureKind::NETWORK));
    }

    public function testBlockedBaseAndDoubling(): void
    {
        $calculator = new CooldownCalculator(new FixedRandomSource([0.5]));

        $this->assertSame(3600, $calculator->cooldownSeconds(1, FailureKind::BLOCKED));
        $this->assertSame(7200, $calculator->cooldownSeconds(2, FailureKind::BLOCKED));
    }

    public function testCapAtTwelveHoursBeforeJitter(): void
    {
        $calculator = new CooldownCalculator(new FixedRandomSource([0.5]));

        $this->assertSame(CooldownCalculator::CAP_SECONDS, $calculator->cooldownSeconds(6, FailureKind::BLOCKED));
        $this->assertSame(CooldownCalculator::CAP_SECONDS, $calculator->cooldownSeconds(30, FailureKind::NETWORK));
    }

    public function testJitterBounds(): void
    {
        $low = new CooldownCalculator(new FixedRandomSource([0.0]));
        $high = new CooldownCalculator(new FixedRandomSource([1.0]));

        $this->assertSame(480, $low->cooldownSeconds(1, FailureKind::NETWORK));
        $this->assertSame(720, $high->cooldownSeconds(1, FailureKind::NETWORK));
    }

    public function testDeadThresholdAtFiveFailures(): void
    {
        $calculator = new CooldownCalculator(new FixedRandomSource([0.5]));

        $this->assertFalse($calculator->isDead(4));
        $this->assertTrue($calculator->isDead(5));
        $this->assertTrue($calculator->isDead(6));
    }
}
