<?php

declare(strict_types=1);

namespace App\Proxy;

use App\Entity\ProxyState;
use App\Enum\ProxyHealth;
use App\Enum\ProxyOutcome;

final class ProxyStateUpdater
{
    public const EWMA_ALPHA = 0.2;

    public function __construct(private readonly CooldownCalculator $cooldowns)
    {
    }

    /**
     * Applies an outcome to proxy health state.
     *
     * @return bool False when the outcome was target_error and proxy health was left untouched.
     */
    public function apply(
        ProxyState $state,
        ProxyOutcome $outcome,
        \DateTimeImmutable $now,
        ?float $latencyMs = null,
    ): bool {
        if ($outcome === ProxyOutcome::TARGET_ERROR) {
            return false;
        }

        if ($outcome === ProxyOutcome::SUCCESS) {
            $state->setSuccessCount($state->getSuccessCount() + 1);
            $state->setConsecutiveFailures(0);
            $state->setState(ProxyHealth::HEALTHY);
            $state->setCooldownUntil(null);
            $state->setLastUsedAt($now);

            if ($latencyMs !== null) {
                $previous = $state->getEwmaLatencyMs();
                $state->setEwmaLatencyMs($previous === null
                    ? $latencyMs
                    : self::EWMA_ALPHA * $latencyMs + (1 - self::EWMA_ALPHA) * $previous);
            }

            return true;
        }

        $state->setFailCount($state->getFailCount() + 1);
        $failures = $state->getConsecutiveFailures() + 1;
        $state->setConsecutiveFailures($failures);
        $state->setLastUsedAt($now);

        if ($outcome === ProxyOutcome::BLOCKED) {
            $state->setBlockCount($state->getBlockCount() + 1);
        }

        if ($this->cooldowns->isDead($failures)) {
            $state->setState(ProxyHealth::DEAD);
            $state->setCooldownUntil(null);

            return true;
        }

        $seconds = $this->cooldowns->cooldownSeconds($failures, FailureKind::fromOutcome($outcome));
        $state->setState(ProxyHealth::COOLING);
        $state->setCooldownUntil($now->modify(sprintf('+%d seconds', $seconds)));

        return true;
    }
}
