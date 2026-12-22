<?php

declare(strict_types=1);

namespace App\Proxy;

use App\Enum\ProxyTarget;

/**
 * Pure premium traffic budget policy; persistence/aggregation stays outside this class.
 *
 * GB is decimal (1 GB = 1_000_000_000 bytes), so the default monthly cap is
 * 450_000_000 bytes and the 80% warning threshold is 360_000_000 bytes.
 *
 * The 60/40 search/image reservation is a default pending explicit user
 * confirmation and can be overridden through the constructor.
 */
final class PremiumBudget
{
    public const BYTES_PER_GB = 1_000_000_000;
    public const DEFAULT_MONTHLY_CAP_BYTES = 450_000_000;
    public const DEFAULT_WARNING_THRESHOLD_RATIO = 0.8;
    public const DEFAULT_SEARCH_SHARE = 0.6;
    public const DEFAULT_IMAGE_SHARE = 0.4;

    private readonly int $monthlyCapBytes;
    private readonly float $warningThresholdRatio;
    private readonly float $searchShare;
    private readonly float $imageShare;

    public function __construct(
        int $monthlyCapBytes = self::DEFAULT_MONTHLY_CAP_BYTES,
        float $warningThresholdRatio = self::DEFAULT_WARNING_THRESHOLD_RATIO,
        ?float $searchShare = null,
        ?float $imageShare = null,
    ) {
        $resolvedSearch = $searchShare ?? ($imageShare !== null
            ? 1.0 - $imageShare
            : self::DEFAULT_SEARCH_SHARE);
        $resolvedImage = $imageShare ?? ($searchShare !== null
            ? 1.0 - $searchShare
            : self::DEFAULT_IMAGE_SHARE);

        if ($monthlyCapBytes < 1) {
            throw new \InvalidArgumentException('Monthly cap must be positive.');
        }

        if ($warningThresholdRatio <= 0.0 || $warningThresholdRatio > 1.0) {
            throw new \InvalidArgumentException('Warning threshold ratio must be in (0, 1].');
        }

        if ($resolvedSearch < 0.0 || $resolvedImage < 0.0 || $resolvedSearch + $resolvedImage > 1.0 + 1e-9) {
            throw new \InvalidArgumentException('Search and image shares must be non-negative and sum to at most 1.');
        }

        $this->monthlyCapBytes = $monthlyCapBytes;
        $this->warningThresholdRatio = $warningThresholdRatio;
        $this->searchShare = $resolvedSearch;
        $this->imageShare = $resolvedImage;
    }

    /**
     * Per-target usage defaults to the total monthly usage when not supplied,
     * which is conservative for the 60/40 reservation.
     */
    public function canSpend(
        ProxyTarget $target,
        int $usedThisMonthBytes,
        int $estimatedBytes,
        ?int $usedForTargetThisMonthBytes = null,
    ): bool {
        if ($usedThisMonthBytes < 0 || $estimatedBytes < 0 || ($usedForTargetThisMonthBytes ?? 0) < 0) {
            throw new \InvalidArgumentException('Usage and estimate bytes must be non-negative.');
        }

        $targetUsed = $usedForTargetThisMonthBytes ?? $usedThisMonthBytes;

        return $usedThisMonthBytes + $estimatedBytes <= $this->monthlyCapBytes
            && $targetUsed + $estimatedBytes <= $this->shareBytesFor($target);
    }

    public function status(int $usedThisMonthBytes): PremiumBudgetStatus
    {
        if ($usedThisMonthBytes >= $this->monthlyCapBytes) {
            return PremiumBudgetStatus::EXHAUSTED;
        }

        if ($usedThisMonthBytes >= $this->warningThresholdBytes()) {
            return PremiumBudgetStatus::WARNING;
        }

        return PremiumBudgetStatus::OK;
    }

    public function getMonthlyCapBytes(): int
    {
        return $this->monthlyCapBytes;
    }

    public function getWarningThresholdBytes(): int
    {
        return $this->warningThresholdBytes();
    }

    public function getSearchShare(): float
    {
        return $this->searchShare;
    }

    public function getImageShare(): float
    {
        return $this->imageShare;
    }

    public function shareBytesFor(ProxyTarget $target): int
    {
        $share = match ($target) {
            ProxyTarget::WILLHABEN_SEARCH, ProxyTarget::IMMOSCOUT_SEARCH => $this->searchShare,
            // DIRECT_IMAGE is grouped with image targets conservatively until confirmed otherwise.
            ProxyTarget::WILLHABEN_IMAGE, ProxyTarget::IMMOSCOUT_IMAGE, ProxyTarget::DIRECT_IMAGE => $this->imageShare,
            // Neutral prefilter probes do not consume premium traffic budget.
            ProxyTarget::NEUTRAL => 0.0,
        };

        return (int) round($this->monthlyCapBytes * $share);
    }

    private function warningThresholdBytes(): int
    {
        return (int) round($this->monthlyCapBytes * $this->warningThresholdRatio);
    }
}
