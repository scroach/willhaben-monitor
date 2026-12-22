<?php

declare(strict_types=1);

namespace App\Proxy;

/**
 * Injectable randomness source so jitter and selector tiebreaks are deterministic in tests.
 */
interface RandomSource
{
    /**
     * @return float Uniform value in [0, 1)
     */
    public function nextFloat(): float;
}
