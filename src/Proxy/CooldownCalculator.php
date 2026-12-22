<?php

declare(strict_types=1);

namespace App\Proxy;

final class CooldownCalculator
{
    public const NETWORK_BASE_SECONDS = 600;
    public const BLOCKED_BASE_SECONDS = 3600;
    public const CAP_SECONDS = 12 * 3600;
    public const DEAD_THRESHOLD = 5;

    private const JITTER_MIN = 0.8;
    private const JITTER_MAX = 1.2;
    private const MAX_EXPONENT = 10;

    public function __construct(private readonly RandomSource $random)
    {
    }

    /**
     * Returns cooldown seconds: min(cap, base * 2^(failures-1)) * jitter.
     *
     * The cap is applied to the base value before jitter, so the final value can
     * reach up to 1.2 * cap.
     */
    public function cooldownSeconds(int $consecutiveFailures, FailureKind $kind): int
    {
        $failures = max(1, $consecutiveFailures);
        $base = $kind === FailureKind::BLOCKED
            ? self::BLOCKED_BASE_SECONDS
            : self::NETWORK_BASE_SECONDS;

        $exponent = min($failures - 1, self::MAX_EXPONENT);
        $capped = min(self::CAP_SECONDS, $base * (2 ** $exponent));
        $jitter = self::JITTER_MIN + (self::JITTER_MAX - self::JITTER_MIN) * $this->random->nextFloat();

        return (int) round($capped * $jitter);
    }

    public function isDead(int $consecutiveFailures): bool
    {
        return $consecutiveFailures >= self::DEAD_THRESHOLD;
    }
}
