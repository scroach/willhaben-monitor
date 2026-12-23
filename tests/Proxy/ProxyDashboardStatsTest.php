<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Entity\PremiumProxy;
use App\Entity\ProxyRefreshRun;
use App\Entity\ProxyState;
use App\Enum\ProxyHealth;
use App\Enum\ProxyTarget;
use App\Proxy\PremiumBudget;
use App\Proxy\PremiumBudgetGuard;
use App\Proxy\PremiumProxySelector;
use App\Proxy\ProxyDashboardStats;
use App\Repository\PremiumProxyRepository;
use App\Repository\PremiumUsageRepository;
use App\Repository\ProxyAttemptRepository;
use App\Repository\ProxyRefreshRunRepository;
use App\Repository\ProxyStateRepository;
use App\Service\SecretBox;
use PHPUnit\Framework\TestCase;

final class ProxyDashboardStatsTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-23 12:00:00', new \DateTimeZone('UTC'));
    }

    public function testPoolOverviewAndDirectCooldown(): void
    {
        $pool = ProxyDashboardStats::buildPoolOverview([
            ProxyHealth::HEALTHY->value => 10,
            ProxyHealth::COOLING->value => 3,
            ProxyHealth::DEAD->value => 2,
        ]);

        $this->assertSame(['total' => 15, 'healthy' => 10, 'cooling' => 3, 'dead' => 2], $pool);

        $direct = ProxyDashboardStats::buildDirect([
            'state' => ProxyHealth::COOLING->value,
            'cooldownUntil' => $this->now->modify('+5 minutes'),
        ], $this->now);
        $this->assertTrue($direct['exists']);
        $this->assertSame(5, $direct['remainingMinutes']);

        $noDirect = ProxyDashboardStats::buildDirect(null, $this->now);
        $this->assertFalse($noDirect['exists']);
        $this->assertNull($noDirect['remainingMinutes']);
    }

    public function testTargetStatsExcludeNeutralAndComputeRates(): void
    {
        $rows = ProxyDashboardStats::buildTargetStats([
            ['target' => ProxyTarget::WILLHABEN_SEARCH->value, 'total' => 4, 'successCount' => 3, 'avgLatencyMs' => 120.5],
            ['target' => ProxyTarget::NEUTRAL->value, 'total' => 100, 'successCount' => 50, 'avgLatencyMs' => 50.0],
            ['target' => ProxyTarget::WILLHABEN_IMAGE->value, 'total' => 0, 'successCount' => 0, 'avgLatencyMs' => null],
        ]);

        $this->assertCount(2, $rows);
        $this->assertSame('willhaben_search', $rows[0]['target']);
        $this->assertSame(75.0, $rows[0]['rate']);
        $this->assertSame(120.5, $rows[0]['avgLatencyMs']);
        $this->assertSame('willhaben_image', $rows[1]['target']);
        $this->assertSame(0.0, $rows[1]['rate']);
        $this->assertNull($rows[1]['avgLatencyMs']);
    }

    public function testProxyStatsAttachStateFromHostMap(): void
    {
        $rows = ProxyDashboardStats::buildProxyStats([
            ['proxyHost' => '1.2.3.4:8080', 'total' => 10, 'successCount' => 8, 'avgLatencyMs' => 200.0],
            ['proxyHost' => '5.6.7.8:3128', 'total' => 4, 'successCount' => 1, 'avgLatencyMs' => null],
        ], [
            '1.2.3.4:8080' => ProxyHealth::HEALTHY->value,
        ]);

        $this->assertCount(2, $rows);
        $this->assertSame(80.0, $rows[0]['rate']);
        $this->assertSame('healthy', $rows[0]['state']);
        $this->assertSame(25.0, $rows[1]['rate']);
        $this->assertNull($rows[1]['state']);
    }

    public function testCooldownsListOnlyFutureCooldowns(): void
    {
        $rows = ProxyDashboardStats::buildCooldowns([
            ['proxyUrl' => '1.2.3.4:8080', 'cooldownUntil' => $this->now->modify('+90 seconds')],
            ['proxyUrl' => 'expired.example:80', 'cooldownUntil' => $this->now->modify('-1 minute')],
            ['proxyUrl' => 'no-cooldown.example:80', 'cooldownUntil' => null],
        ], $this->now);

        $this->assertCount(1, $rows);
        $this->assertSame('1.2.3.4:8080', $rows[0]['proxyUrl']);
        $this->assertSame(2, $rows[0]['remainingMinutes']);
    }

    public function testPremiumBudgetUsesBudgetConstantsAndShares(): void
    {
        $budget = new PremiumBudget();
        $premium = ProxyDashboardStats::buildPremiumBudget([
            ProxyTarget::WILLHABEN_SEARCH->value => 100_000_000,
            ProxyTarget::IMMOSCOUT_SEARCH->value => 50_000_000,
            ProxyTarget::WILLHABEN_IMAGE->value => 200_000_000,
            ProxyTarget::DIRECT_IMAGE->value => 20_000_000,
        ], $budget, true, 2);

        $this->assertTrue($premium['killSwitchEnabled']);
        $this->assertSame(2, $premium['enabledProxyCount']);
        $this->assertSame(450_000_000, $premium['capBytes']);
        $this->assertSame(0.45, $premium['capGb']);
        $this->assertSame(370_000_000, $premium['usedBytes']);
        $this->assertSame(0.37, $premium['usedGb']);
        $this->assertSame(0.36, $premium['warningThresholdGb']);
        $this->assertSame('warning', $premium['status']);
        $this->assertSame(150_000_000, $premium['searchUsedBytes']);
        $this->assertSame(0.15, $premium['searchUsedGb']);
        $this->assertSame(270_000_000, $premium['searchCapBytes']);
        $this->assertSame(220_000_000, $premium['imageUsedBytes']);
        $this->assertSame(0.22, $premium['imageUsedGb']);
        $this->assertSame(180_000_000, $premium['imageCapBytes']);
        $this->assertEqualsWithDelta(82.222, $premium['usagePercent'], 0.001);
        $this->assertEqualsWithDelta(80.0, $premium['warningPercent'], 0.001);
    }

    public function testBuildViewModelNeverExposesPremiumUrlOrCiphertext(): void
    {
        $url = 'http://proxyuser:supersecret@premium.example.com:8080';
        $secretBox = new SecretBox(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $ciphertext = $secretBox->encrypt($url);
        $premiumProxy = (new PremiumProxy())
            ->setLabel('primary')
            ->setHostPort('premium.example.com:8080')
            ->setEncryptedUrl($ciphertext)
            ->setEnabled(true);

        $direct = (new ProxyState())->setProxyUrl('direct')->setState(ProxyHealth::COOLING)->setCooldownUntil($this->now->modify('+10 minutes'));
        $cooling = (new ProxyState())->setProxyUrl('1.2.3.4:8080')->setState(ProxyHealth::COOLING)->setCooldownUntil($this->now->modify('+3 minutes'));

        $stateRepo = $this->createStub(ProxyStateRepository::class);
        $stateRepo->method('countFreeByState')->willReturn(['healthy' => 1, 'cooling' => 1]);
        $stateRepo->method('findDirectState')->willReturn($direct);
        $stateRepo->method('findCoolingFree')->willReturn([$cooling]);
        $stateRepo->method('findIndexedByProxyUrl')->willReturn(['1.2.3.4:8080' => $cooling]);

        $usageRepo = $this->createStub(PremiumUsageRepository::class);
        $usageRepo->method('sumBytesByTargetSince')->willReturn([
            ProxyTarget::WILLHABEN_SEARCH->value => 10_000_000,
        ]);

        $attemptRepo = $this->createStub(ProxyAttemptRepository::class);
        $attemptRepo->method('findRecentSuccessfulBytes')->willReturn([]);
        $attemptRepo->method('aggregateByTargetSince')->willReturn([
            ['target' => ProxyTarget::WILLHABEN_SEARCH->value, 'total' => 2, 'successCount' => 2, 'avgLatencyMs' => 100.0],
        ]);
        $attemptRepo->method('aggregateByProxySince')->willReturn([
            ['proxyHost' => '1.2.3.4:8080', 'total' => 2, 'successCount' => 2, 'avgLatencyMs' => 100.0],
        ]);

        $run = (new ProxyRefreshRun($this->now->modify('-1 hour')))
            ->setStatus(ProxyRefreshRun::STATUS_SUCCESS)
            ->setFinishedAt($this->now->modify('-59 minutes'))
            ->setFetchedCount(4)
            ->setCheckedCount(3)
            ->setVerifiedCount(2);
        $runRepo = $this->createStub(ProxyRefreshRunRepository::class);
        $runRepo->method('findLatest')->willReturn($run);

        $premiumRepo = $this->createStub(PremiumProxyRepository::class);
        $premiumRepo->method('findBy')->willReturn([$premiumProxy]);
        $premiumRepo->method('findEnabled')->willReturn([$premiumProxy]);

        $guard = new PremiumBudgetGuard(
            new PremiumBudget(),
            $usageRepo,
            $attemptRepo,
            new FixedClock($this->now),
            new CapturingLogger(),
        );
        $selector = new PremiumProxySelector($premiumRepo, $secretBox, new FixedRandomSource([0.5]), false);

        $stats = new ProxyDashboardStats(
            $stateRepo,
            $attemptRepo,
            $premiumRepo,
            $guard,
            $runRepo,
            $selector,
            new FixedClock($this->now),
        );

        $viewModel = $stats->build();
        $encoded = json_encode($viewModel, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString($url, $encoded);
        $this->assertStringNotContainsString('proxyuser', $encoded);
        $this->assertStringNotContainsString('supersecret', $encoded);
        $this->assertStringNotContainsString($ciphertext, $encoded);
        $this->assertStringNotContainsString('@', $encoded);
        $this->assertStringNotContainsString('encryptedUrl', $encoded);
        $this->assertSame('premium.example.com:8080', $viewModel['premiumProxies'][0]['hostPort']);
        $this->assertSame('primary', $viewModel['premiumProxies'][0]['label']);
        $this->assertFalse($viewModel['premium']['killSwitchEnabled']);
        $this->assertFalse($viewModel['premiumKeyConfigured']);
        $this->assertSame(10, $viewModel['direct']['remainingMinutes']);
        $this->assertSame(3, $viewModel['cooldowns'][0]['remainingMinutes']);
        $this->assertSame(4, $viewModel['lastRefresh']['fetchedCount']);
    }

    public function testPremiumKeyConfiguredCheckDoesNotExposeKey(): void
    {
        $this->assertFalse(ProxyDashboardStats::isPremiumKeyConfigured(null));
        $this->assertFalse(ProxyDashboardStats::isPremiumKeyConfigured(''));
        $this->assertFalse(ProxyDashboardStats::isPremiumKeyConfigured('not base64'));
        $this->assertFalse(ProxyDashboardStats::isPremiumKeyConfigured(base64_encode('too-short')));
        $this->assertTrue(ProxyDashboardStats::isPremiumKeyConfigured(base64_encode(str_repeat("\x01", SODIUM_CRYPTO_SECRETBOX_KEYBYTES))));
    }
}
