<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Entity\ProxyState;
use App\Enum\ProxyHealth;
use App\Enum\ProxyOutcome;
use App\Proxy\CooldownCalculator;
use App\Proxy\ProxyStateUpdater;
use PHPUnit\Framework\TestCase;

final class ProxyStateUpdaterTest extends TestCase
{
    private \DateTimeImmutable $now;
    private ProxyStateUpdater $updater;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-23 12:00:00');
        $this->updater = new ProxyStateUpdater(
            new CooldownCalculator(new FixedRandomSource([0.5])),
        );
    }

    public function testSuccessResetsFailuresAndCooldownAndUpdatesEwma(): void
    {
        $state = $this->state();
        $state->setState(ProxyHealth::COOLING);
        $state->setConsecutiveFailures(3);
        $state->setCooldownUntil($this->now->modify('+10 minutes'));
        $state->setEwmaLatencyMs(1000.0);
        $state->setSuccessCount(2);
        $state->setFailCount(4);

        $changed = $this->updater->apply($state, ProxyOutcome::SUCCESS, $this->now, 2000.0);

        $this->assertTrue($changed);
        $this->assertSame(3, $state->getSuccessCount());
        $this->assertSame(4, $state->getFailCount());
        $this->assertSame(0, $state->getConsecutiveFailures());
        $this->assertSame(ProxyHealth::HEALTHY, $state->getState());
        $this->assertNull($state->getCooldownUntil());
        $this->assertEquals($this->now, $state->getLastUsedAt());
        $this->assertSame(1200.0, $state->getEwmaLatencyMs());
    }

    public function testSuccessWithNoLatencyKeepsEwmaUnknown(): void
    {
        $state = $this->state();

        $this->updater->apply($state, ProxyOutcome::SUCCESS, $this->now);

        $this->assertNull($state->getEwmaLatencyMs());
        $this->assertSame(1, $state->getSuccessCount());
    }

    public function testNetworkFailureSetsCoolingCooldown(): void
    {
        $state = $this->state();

        $this->updater->apply($state, ProxyOutcome::NETWORK_ERROR, $this->now);

        $this->assertSame(ProxyHealth::COOLING, $state->getState());
        $this->assertSame(1, $state->getFailCount());
        $this->assertSame(1, $state->getConsecutiveFailures());
        $this->assertSame(0, $state->getBlockCount());
        $this->assertEquals($this->now->modify('+600 seconds'), $state->getCooldownUntil());
    }

    public function testBlockedIncrementsBlockCount(): void
    {
        $state = $this->state();
        $state->setBlockCount(2);

        $this->updater->apply($state, ProxyOutcome::BLOCKED, $this->now);

        $this->assertSame(3, $state->getBlockCount());
        $this->assertSame(1, $state->getFailCount());
        $this->assertSame(ProxyHealth::COOLING, $state->getState());
        $this->assertEquals($this->now->modify('+3600 seconds'), $state->getCooldownUntil());
    }

    public function testFifthConsecutiveFailureMarksDeadWithoutCooldown(): void
    {
        $state = $this->state();
        $state->setConsecutiveFailures(4);

        $this->updater->apply($state, ProxyOutcome::NETWORK_ERROR, $this->now);

        $this->assertSame(5, $state->getConsecutiveFailures());
        $this->assertSame(ProxyHealth::DEAD, $state->getState());
        $this->assertNull($state->getCooldownUntil());
    }

    public function testTargetErrorLeavesProxyStateUnchanged(): void
    {
        $state = $this->state();
        $state->setState(ProxyHealth::COOLING);
        $state->setConsecutiveFailures(2);
        $state->setFailCount(3);
        $state->setBlockCount(1);
        $cooldown = $this->now->modify('+5 minutes');
        $state->setCooldownUntil($cooldown);
        $state->setLastUsedAt($this->now->modify('-1 hour'));

        $changed = $this->updater->apply($state, ProxyOutcome::TARGET_ERROR, $this->now);

        $this->assertFalse($changed);
        $this->assertSame(ProxyHealth::COOLING, $state->getState());
        $this->assertSame(2, $state->getConsecutiveFailures());
        $this->assertSame(3, $state->getFailCount());
        $this->assertSame(1, $state->getBlockCount());
        $this->assertEquals($cooldown, $state->getCooldownUntil());
        $this->assertEquals($this->now->modify('-1 hour'), $state->getLastUsedAt());
    }

    private function state(): ProxyState
    {
        return (new ProxyState())->setProxyUrl('203.0.113.10:8080');
    }
}
