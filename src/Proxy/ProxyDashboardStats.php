<?php

declare(strict_types=1);

namespace App\Proxy;

use App\Entity\PremiumProxy;
use App\Entity\ProxyRefreshRun;
use App\Entity\ProxyState;
use App\Enum\ProxyHealth;
use App\Enum\ProxyTarget;
use App\Repository\PremiumProxyRepository;
use App\Repository\ProxyAttemptRepository;
use App\Repository\ProxyRefreshRunRepository;
use App\Repository\ProxyStateRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Read model for the /proxies dashboard.
 *
 * Pure computation methods accept plain rows/arrays so they can be tested
 * without a database; build() gathers the rows from repositories.
 */
final class ProxyDashboardStats
{
    public const STATS_WINDOW_DAYS = 7;
    public const TOP_PROXIES_LIMIT = 20;

    public function __construct(
        private readonly ProxyStateRepository $states,
        private readonly ProxyAttemptRepository $attempts,
        private readonly PremiumProxyRepository $premiumProxies,
        private readonly PremiumBudgetGuard $budgetGuard,
        private readonly ProxyRefreshRunRepository $refreshRuns,
        private readonly PremiumProxySelector $premiumSelector,
        private readonly Clock $clock,
        #[Autowire('%env(default::PREMIUM_PROXY_KEY)%')]
        private readonly ?string $premiumProxyKey = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $now = $this->clock->now();
        $from = $now->modify(sprintf('-%d days', self::STATS_WINDOW_DAYS));
        $direct = $this->states->findDirectState();
        $cooling = $this->states->findCoolingFree($now);
        $statesByHost = [];
        foreach ($this->states->findIndexedByProxyUrl() as $host => $state) {
            $statesByHost[$host] = $state->getState()->value;
        }

        $premiumRows = $this->premiumProxies->findBy([], ['id' => 'ASC']);
        $enabledPremium = count(array_filter($premiumRows, static fn (PremiumProxy $proxy): bool => $proxy->isEnabled()));

        $premium = self::buildPremiumBudget(
            $this->budgetGuard->usageByTargetThisMonth(),
            $this->budgetGuard->budget(),
            $this->premiumSelector->isEnabled(),
            $enabledPremium,
        );

        return [
            'pool' => self::buildPoolOverview($this->states->countFreeByState()),
            'direct' => self::buildDirect($direct !== null ? [
                'state' => $direct->getState()->value,
                'cooldownUntil' => $direct->getCooldownUntil(),
            ] : null, $now),
            'lastRefresh' => self::buildLastRefresh($this->refreshRuns->findLatest()),
            'targets' => self::buildTargetStats($this->attempts->aggregateByTargetSince($from)),
            'proxies' => self::buildProxyStats(
                $this->attempts->aggregateByProxySince($from, self::TOP_PROXIES_LIMIT),
                $statesByHost,
            ),
            'cooldowns' => self::buildCooldowns(array_map(
                static fn (ProxyState $state): array => [
                    'proxyUrl' => $state->getProxyUrl(),
                    'cooldownUntil' => $state->getCooldownUntil(),
                ],
                $cooling,
            ), $now),
            'premium' => $premium,
            'premiumProxies' => self::buildPremiumProxyRows($premiumRows),
            'premiumKeyConfigured' => self::isPremiumKeyConfigured($this->premiumProxyKey),
        ];
    }

    public static function isPremiumKeyConfigured(?string $encodedKey): bool
    {
        if ($encodedKey === null || trim($encodedKey) === '') {
            return false;
        }

        $decoded = base64_decode($encodedKey, true);

        return $decoded !== false && strlen($decoded) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES;
    }

    /**
     * @param array<string, int> $countsByState
     *
     * @return array{total: int, healthy: int, cooling: int, dead: int}
     */
    public static function buildPoolOverview(array $countsByState): array
    {
        $healthy = (int) ($countsByState[ProxyHealth::HEALTHY->value] ?? 0);
        $cooling = (int) ($countsByState[ProxyHealth::COOLING->value] ?? 0);
        $dead = (int) ($countsByState[ProxyHealth::DEAD->value] ?? 0);

        return [
            'total' => $healthy + $cooling + $dead,
            'healthy' => $healthy,
            'cooling' => $cooling,
            'dead' => $dead,
        ];
    }

    /**
     * @param array{state: string, cooldownUntil: ?\DateTimeImmutable}|null $direct
     *
     * @return array{exists: bool, state: ?string, cooldownUntil: ?\DateTimeImmutable, remainingMinutes: ?int}
     */
    public static function buildDirect(?array $direct, \DateTimeImmutable $now): array
    {
        if ($direct === null) {
            return ['exists' => false, 'state' => null, 'cooldownUntil' => null, 'remainingMinutes' => null];
        }

        $remaining = self::remainingMinutes($direct['cooldownUntil'] ?? null, $now);

        return [
            'exists' => true,
            'state' => $direct['state'] ?? null,
            'cooldownUntil' => $direct['cooldownUntil'] ?? null,
            'remainingMinutes' => $remaining,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function buildLastRefresh(?ProxyRefreshRun $run): ?array
    {
        if ($run === null) {
            return null;
        }

        return [
            'startedAt' => $run->getStartedAt(),
            'finishedAt' => $run->getFinishedAt(),
            'status' => $run->getStatus(),
            'fetchedCount' => $run->getFetchedCount(),
            'checkedCount' => $run->getCheckedCount(),
            'verifiedCount' => $run->getVerifiedCount(),
            'error' => $run->getError(),
        ];
    }

    /**
     * @param list<array{target: string, total: int, successCount: int, avgLatencyMs: ?float}> $rows
     *
     * @return list<array{target: string, total: int, successCount: int, rate: float, avgLatencyMs: ?float}>
     */
    public static function buildTargetStats(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $target = (string) ($row['target'] ?? '');
            if ($target === '' || $target === ProxyTarget::NEUTRAL->value) {
                continue;
            }

            $total = max(0, (int) ($row['total'] ?? 0));
            $success = max(0, (int) ($row['successCount'] ?? 0));
            $result[] = [
                'target' => $target,
                'total' => $total,
                'successCount' => $success,
                'rate' => self::rate($success, $total),
                'avgLatencyMs' => isset($row['avgLatencyMs']) ? (float) $row['avgLatencyMs'] : null,
            ];
        }

        return $result;
    }

    /**
     * @param list<array{proxyHost: string, total: int, successCount: int, avgLatencyMs: ?float}> $rows
     * @param array<string, string>                                                              $statesByHost
     *
     * @return list<array{hostPort: string, total: int, successCount: int, rate: float, avgLatencyMs: ?float, state: ?string}>
     */
    public static function buildProxyStats(array $rows, array $statesByHost = []): array
    {
        $result = [];
        foreach ($rows as $row) {
            $host = (string) ($row['proxyHost'] ?? '');
            if ($host === '') {
                continue;
            }

            $total = max(0, (int) ($row['total'] ?? 0));
            $success = max(0, (int) ($row['successCount'] ?? 0));
            $result[] = [
                'hostPort' => $host,
                'total' => $total,
                'successCount' => $success,
                'rate' => self::rate($success, $total),
                'avgLatencyMs' => isset($row['avgLatencyMs']) ? (float) $row['avgLatencyMs'] : null,
                'state' => $statesByHost[$host] ?? null,
            ];
        }

        return $result;
    }

    /**
     * @param list<array{proxyUrl: ?string, cooldownUntil: ?\DateTimeImmutable}> $rows
     *
     * @return list<array{proxyUrl: string, cooldownUntil: ?\DateTimeImmutable, remainingMinutes: int}>
     */
    public static function buildCooldowns(array $rows, \DateTimeImmutable $now): array
    {
        $result = [];
        foreach ($rows as $row) {
            $url = (string) ($row['proxyUrl'] ?? '');
            if ($url === '') {
                continue;
            }

            $remaining = self::remainingMinutes($row['cooldownUntil'] ?? null, $now);
            if ($remaining === null) {
                continue;
            }

            $result[] = [
                'proxyUrl' => $url,
                'cooldownUntil' => $row['cooldownUntil'] ?? null,
                'remainingMinutes' => $remaining,
            ];
        }

        return $result;
    }

    /**
     * @param array<string, int> $usageByTarget month-to-date bytes keyed by ProxyTarget value
     *
     * @return array<string, mixed>
     */
    public static function buildPremiumBudget(
        array $usageByTarget,
        PremiumBudget $budget,
        bool $killSwitchEnabled,
        int $enabledPremiumCount,
    ): array {
        $capBytes = $budget->getMonthlyCapBytes();
        $warningBytes = $budget->getWarningThresholdBytes();
        $usedBytes = array_sum(array_map('intval', $usageByTarget));
        $searchCapBytes = $budget->shareBytesFor(ProxyTarget::WILLHABEN_SEARCH);
        $imageCapBytes = $budget->shareBytesFor(ProxyTarget::WILLHABEN_IMAGE);
        $searchUsedBytes = self::sumTargets($usageByTarget, [
            ProxyTarget::WILLHABEN_SEARCH->value,
            ProxyTarget::IMMOSCOUT_SEARCH->value,
        ]);
        $imageUsedBytes = self::sumTargets($usageByTarget, [
            ProxyTarget::WILLHABEN_IMAGE->value,
            ProxyTarget::IMMOSCOUT_IMAGE->value,
            ProxyTarget::DIRECT_IMAGE->value,
        ]);

        return [
            'killSwitchEnabled' => $killSwitchEnabled,
            'enabledProxyCount' => $enabledPremiumCount,
            'capBytes' => $capBytes,
            'capGb' => $capBytes / PremiumBudget::BYTES_PER_GB,
            'usedBytes' => $usedBytes,
            'usedGb' => $usedBytes / PremiumBudget::BYTES_PER_GB,
            'warningThresholdBytes' => $warningBytes,
            'warningThresholdGb' => $warningBytes / PremiumBudget::BYTES_PER_GB,
            'usagePercent' => self::percentOf($usedBytes, $capBytes),
            'warningPercent' => self::percentOf($warningBytes, $capBytes),
            'status' => $budget->status($usedBytes)->value,
            'searchSharePercent' => $budget->getSearchShare() * 100,
            'imageSharePercent' => $budget->getImageShare() * 100,
            'searchUsedBytes' => $searchUsedBytes,
            'searchUsedGb' => $searchUsedBytes / PremiumBudget::BYTES_PER_GB,
            'searchCapBytes' => $searchCapBytes,
            'searchCapGb' => $searchCapBytes / PremiumBudget::BYTES_PER_GB,
            'searchUsagePercent' => self::percentOf($searchUsedBytes, $searchCapBytes),
            'imageUsedBytes' => $imageUsedBytes,
            'imageUsedGb' => $imageUsedBytes / PremiumBudget::BYTES_PER_GB,
            'imageCapBytes' => $imageCapBytes,
            'imageCapGb' => $imageCapBytes / PremiumBudget::BYTES_PER_GB,
            'imageUsagePercent' => self::percentOf($imageUsedBytes, $imageCapBytes),
        ];
    }

    /**
     * @param PremiumProxy[] $rows
     *
     * @return list<array{id: ?int, label: ?string, hostPort: ?string, enabled: bool, createdAt: \DateTimeImmutable}>
     */
    public static function buildPremiumProxyRows(array $rows): array
    {
        return array_map(static fn (PremiumProxy $proxy): array => [
            'id' => $proxy->getId(),
            'label' => $proxy->getLabel(),
            'hostPort' => $proxy->getHostPort(),
            'enabled' => $proxy->isEnabled(),
            'createdAt' => $proxy->getCreatedAt(),
        ], $rows);
    }

    private static function rate(int $success, int $total): float
    {
        return $total > 0 ? $success / $total * 100.0 : 0.0;
    }

    private static function remainingMinutes(?\DateTimeImmutable $until, \DateTimeImmutable $now): ?int
    {
        if ($until === null) {
            return null;
        }

        $seconds = $until->getTimestamp() - $now->getTimestamp();

        return $seconds > 0 ? (int) ceil($seconds / 60) : null;
    }

    private static function percentOf(int $used, int $cap): float
    {
        return $cap > 0 ? min(100.0, $used / $cap * 100.0) : 0.0;
    }

    /**
     * @param array<string, int> $usageByTarget
     * @param string[]           $targets
     */
    private static function sumTargets(array $usageByTarget, array $targets): int
    {
        $total = 0;
        foreach ($targets as $target) {
            $total += (int) ($usageByTarget[$target] ?? 0);
        }

        return $total;
    }
}
