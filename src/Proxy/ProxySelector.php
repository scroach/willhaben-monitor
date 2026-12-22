<?php

declare(strict_types=1);

namespace App\Proxy;

use App\Entity\ProxyState;
use App\Enum\ProxyHealth;

final class ProxySelector
{
    private const LATENCY_HALF_WEIGHT_MS = 5000.0;
    private const UNKNOWN_LATENCY_FACTOR = 0.5;
    private const RANDOM_TIEBREAK_MAX = 0.05;

    public function __construct(private readonly RandomSource $random)
    {
    }

    /**
     * @param ProxyState[] $candidates
     * @param string[]     $excludedHosts Normalized host:port values matching ProxyState.proxyUrl
     *
     * @return ProxyState[]
     */
    public function select(
        array $candidates,
        array $excludedHosts,
        \DateTimeImmutable $now,
        int $limit = 5,
    ): array {
        if ($limit <= 0) {
            return [];
        }

        $excluded = array_fill_keys($excludedHosts, true);
        $scored = [];

        foreach ($candidates as $candidate) {
            $url = $candidate->getProxyUrl();
            if ($url === null || isset($excluded[$url])) {
                continue;
            }

            if (!$this->isEligible($candidate, $now)) {
                continue;
            }

            $scored[] = [
                'proxy' => $candidate,
                'score' => $this->baseScore($candidate) + $this->random->nextFloat() * self::RANDOM_TIEBREAK_MAX,
            ];
        }

        usort($scored, static function (array $left, array $right): int {
            $comparison = $right['score'] <=> $left['score'];
            if ($comparison !== 0) {
                return $comparison;
            }

            return strcmp((string) $left['proxy']->getProxyUrl(), (string) $right['proxy']->getProxyUrl());
        });

        return array_map(
            static fn (array $row): ProxyState => $row['proxy'],
            array_slice($scored, 0, $limit),
        );
    }

    private function isEligible(ProxyState $state, \DateTimeImmutable $now): bool
    {
        if ($state->getState() === ProxyHealth::HEALTHY) {
            return true;
        }

        if ($state->getState() !== ProxyHealth::COOLING) {
            return false;
        }

        $cooldownUntil = $state->getCooldownUntil();

        return $cooldownUntil !== null && $cooldownUntil <= $now;
    }

    private function baseScore(ProxyState $state): float
    {
        $successes = $state->getSuccessCount();
        $failures = $state->getFailCount();
        $successRate = ($successes + 1) / ($successes + $failures + 2);

        $latency = $state->getEwmaLatencyMs();
        $latencyFactor = $latency === null
            ? self::UNKNOWN_LATENCY_FACTOR
            : 1.0 / (1.0 + max(0.0, $latency) / self::LATENCY_HALF_WEIGHT_MS);

        return $successRate * $latencyFactor;
    }
}
