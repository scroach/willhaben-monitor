<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Entity\ProxyState;
use App\Enum\ProxyHealth;
use App\Proxy\ProxySelector;
use PHPUnit\Framework\TestCase;

final class ProxySelectorTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-23 12:00:00');
    }

    public function testExcludesDeadAndCoolingNotExpired(): void
    {
        $healthy = $this->proxy('healthy:1');
        $cooling = $this->proxy('cooling:1', ProxyHealth::COOLING)
            ->setCooldownUntil($this->now->modify('+1 second'));
        $dead = $this->proxy('dead:1', ProxyHealth::DEAD);
        $expired = $this->proxy('expired:1', ProxyHealth::COOLING)
            ->setCooldownUntil($this->now->modify('-1 second'));

        $selector = new ProxySelector(new FixedRandomSource([0.0]));
        $selected = $selector->select([$healthy, $cooling, $dead, $expired], [], $this->now, 10);

        $urls = array_map(static fn (ProxyState $p): ?string => $p->getProxyUrl(), $selected);
        $this->assertContains('healthy:1', $urls);
        $this->assertContains('expired:1', $urls);
        $this->assertNotContains('cooling:1', $urls);
        $this->assertNotContains('dead:1', $urls);
    }

    public function testReturnsAtMostLimit(): void
    {
        $candidates = [];
        for ($i = 0; $i < 8; $i++) {
            $candidates[] = $this->proxy('proxy:'.$i);
        }

        $selector = new ProxySelector(new FixedRandomSource([0.0]));
        $selected = $selector->select($candidates, [], $this->now, 3);

        $this->assertCount(3, $selected);
    }

    public function testExcludesAlreadyTriedHosts(): void
    {
        $one = $this->proxy('one:1');
        $two = $this->proxy('two:2');
        $three = $this->proxy('three:3');

        $selector = new ProxySelector(new FixedRandomSource([0.0]));
        $selected = $selector->select([$one, $two, $three], ['one:1', 'three:3'], $this->now, 5);

        $this->assertCount(1, $selected);
        $this->assertSame('two:2', $selected[0]->getProxyUrl());
    }

    public function testHigherSuccessRateAndLowerLatencyRanksFirstWithFixedRandom(): void
    {
        $better = $this->proxy('better:1')
            ->setSuccessCount(10)
            ->setFailCount(0)
            ->setEwmaLatencyMs(200.0);
        $worse = $this->proxy('worse:1')
            ->setSuccessCount(0)
            ->setFailCount(10)
            ->setEwmaLatencyMs(4000.0);

        $selector = new ProxySelector(new FixedRandomSource([0.0]));
        $selected = $selector->select([$worse, $better], [], $this->now, 2);

        $this->assertSame('better:1', $selected[0]->getProxyUrl());
    }

    public function testUnknownLatencyUsesHalfFactor(): void
    {
        $unknown = $this->proxy('unknown:1');
        $verySlow = $this->proxy('slow:1')->setEwmaLatencyMs(10000.0);

        $selector = new ProxySelector(new FixedRandomSource([0.0]));
        $selected = $selector->select([$verySlow, $unknown], [], $this->now, 2);

        $this->assertSame('unknown:1', $selected[0]->getProxyUrl());
    }

    public function testNonPositiveLimitReturnsEmpty(): void
    {
        $selector = new ProxySelector(new FixedRandomSource([0.0]));

        $this->assertSame([], $selector->select([$this->proxy('a:1')], [], $this->now, 0));
    }

    private function proxy(string $url, ProxyHealth $health = ProxyHealth::HEALTHY): ProxyState
    {
        return (new ProxyState())->setProxyUrl($url)->setState($health);
    }
}
