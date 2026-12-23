<?php

declare(strict_types=1);

namespace App\Proxy;

use App\Entity\PremiumUsage;
use App\Enum\ProxyTarget;
use App\Repository\PremiumUsageRepository;
use App\Repository\ProxyAttemptRepository;
use Psr\Log\LoggerInterface;

/**
 * DB-backed premium traffic budget guard.
 *
 * Month-to-date usage is summed from premium_usage for the calendar month in
 * Europe/Vienna (stored timestamps are UTC, so the month boundary is converted
 * to UTC before querying). The pure PremiumBudget class still performs the
 * actual cap/share math via canSpend().
 *
 * Warnings/refusals are logged once per calendar month (and once per target
 * share group for refusals) so a long-running worker does not spam the log.
 */
final class PremiumBudgetGuard
{
    public const DEFAULT_SEARCH_ESTIMATE_BYTES = 300_000;
    public const DEFAULT_IMAGE_ESTIMATE_BYTES = 500_000;
    public const ESTIMATE_SAMPLE_SIZE = 20;
    public const TIMEZONE = 'Europe/Vienna';

    /** @var array<string, true> */
    private array $logged = [];

    public function __construct(
        private readonly PremiumBudget $budget,
        private readonly PremiumUsageRepository $usageRepository,
        private readonly ProxyAttemptRepository $attemptRepository,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Returns true when one premium call for $target with $estimatedBytes (or
     * the recent median/fallback estimate) fits both the monthly cap and the
     * target share reservation.
     */
    public function canSpend(ProxyTarget $target, ?int $estimatedBytes = null): bool
    {
        $estimate = max(0, $estimatedBytes ?? $this->estimateBytes($target));
        $now = $this->clock->now();
        $usage = $this->usageByTargetThisMonth();
        $totalUsed = array_sum($usage);
        $targetUsed = $this->sumForTargets($usage, $this->sharePeers($target));
        $monthKey = $now->setTimezone(new \DateTimeZone(self::TIMEZONE))->format('Y-m');
        $status = $this->budget->status($totalUsed);

        if ($status === PremiumBudgetStatus::EXHAUSTED) {
            $this->logOnce(
                'exhausted:'.$monthKey,
                'warning',
                sprintf(
                    'Premium proxy budget exhausted: %d of %d bytes used this month; refusing %s traffic.',
                    $totalUsed,
                    $this->budget->getMonthlyCapBytes(),
                    $target->value,
                ),
            );

            return false;
        }

        if ($status === PremiumBudgetStatus::WARNING) {
            $this->logOnce(
                'warning:'.$monthKey,
                'warning',
                sprintf(
                    'Premium proxy budget warning: %d of %d bytes used this month (warning threshold %d).',
                    $totalUsed,
                    $this->budget->getMonthlyCapBytes(),
                    $this->budget->getWarningThresholdBytes(),
                ),
            );
        }

        if (!$this->budget->canSpend($target, $totalUsed, $estimate, $targetUsed)) {
            $this->logOnce(
                'refused:'.$monthKey.':'.$target->value,
                'warning',
                sprintf(
                    'Premium %s traffic refused: total %d/%d bytes, share %d/%d bytes, estimate %d bytes.',
                    $target->value,
                    $totalUsed,
                    $this->budget->getMonthlyCapBytes(),
                    $targetUsed,
                    $this->budget->shareBytesFor($target),
                    $estimate,
                ),
            );

            return false;
        }

        return true;
    }

    /**
     * Median of the last successful proxy_attempt bytes for the target type,
     * falling back to the conservative defaults when there is no history.
     */
    public function estimateBytes(ProxyTarget $target): int
    {
        if ($this->shareGroup($target) === null) {
            return 0;
        }

        $samples = $this->attemptRepository->findRecentSuccessfulBytes(
            $this->sharePeers($target),
            self::ESTIMATE_SAMPLE_SIZE,
        );
        $median = $this->median($samples);

        if ($median !== null) {
            return $median;
        }

        return $this->shareGroup($target) === 'search'
            ? self::DEFAULT_SEARCH_ESTIMATE_BYTES
            : self::DEFAULT_IMAGE_ESTIMATE_BYTES;
    }

    /**
     * @return array<string, int> month-to-date bytes keyed by ProxyTarget value
     */
    public function usageByTargetThisMonth(): array
    {
        return $this->usageRepository->sumBytesByTargetSince($this->monthStartUtc());
    }

    public function totalUsageThisMonth(): int
    {
        return array_sum($this->usageByTargetThisMonth());
    }

    public function shareUsageThisMonth(ProxyTarget $target): int
    {
        return $this->sumForTargets($this->usageByTargetThisMonth(), $this->sharePeers($target));
    }

    public function remainingShareBytes(ProxyTarget $target): int
    {
        return max(0, $this->budget->shareBytesFor($target) - $this->shareUsageThisMonth($target));
    }

    public function statusThisMonth(): PremiumBudgetStatus
    {
        return $this->budget->status($this->totalUsageThisMonth());
    }

    public function budget(): PremiumBudget
    {
        return $this->budget;
    }

    public function recordUsage(ProxyTarget $target, int $bytes, string $proxyHost, \DateTimeImmutable $createdAt): void
    {
        $usage = (new PremiumUsage())
            ->setTarget($target)
            ->setBytes(max(0, $bytes))
            ->setProxyHost($proxyHost)
            ->setCreatedAt($createdAt);
        $this->usageRepository->save($usage);
    }

    private function monthStartUtc(): \DateTimeImmutable
    {
        $local = $this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE));

        return $local
            ->setDate((int) $local->format('Y'), (int) $local->format('n'), 1)
            ->setTime(0, 0)
            ->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * @param array<string, int> $usage
     * @param ProxyTarget[]      $targets
     */
    private function sumForTargets(array $usage, array $targets): int
    {
        $total = 0;
        foreach ($targets as $target) {
            $total += $usage[$target->value] ?? 0;
        }

        return $total;
    }

    /**
     * @param int[] $samples
     */
    private function median(array $samples): ?int
    {
        $values = [];
        foreach ($samples as $sample) {
            if (is_numeric($sample) && (int) $sample >= 0) {
                $values[] = (int) $sample;
            }
        }

        if ($values === []) {
            return null;
        }

        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);
        if ($count % 2 === 1) {
            return $values[$middle];
        }

        return (int) round(($values[$middle - 1] + $values[$middle]) / 2);
    }

    private function shareGroup(ProxyTarget $target): ?string
    {
        return match ($target) {
            ProxyTarget::WILLHABEN_SEARCH, ProxyTarget::IMMOSCOUT_SEARCH => 'search',
            ProxyTarget::WILLHABEN_IMAGE, ProxyTarget::IMMOSCOUT_IMAGE, ProxyTarget::DIRECT_IMAGE => 'image',
            ProxyTarget::NEUTRAL => null,
        };
    }

    /**
     * @return ProxyTarget[]
     */
    private function sharePeers(ProxyTarget $target): array
    {
        return match ($this->shareGroup($target)) {
            'search' => [ProxyTarget::WILLHABEN_SEARCH, ProxyTarget::IMMOSCOUT_SEARCH],
            'image' => [ProxyTarget::WILLHABEN_IMAGE, ProxyTarget::IMMOSCOUT_IMAGE, ProxyTarget::DIRECT_IMAGE],
            default => [],
        };
    }

    private function logOnce(string $key, string $level, string $message): void
    {
        if (isset($this->logged[$key])) {
            return;
        }

        $this->logged[$key] = true;
        $this->logger->log($level, $message);
    }
}
