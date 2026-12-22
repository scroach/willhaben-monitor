<?php

declare(strict_types=1);

namespace App\Proxy;

final class RetryBudget
{
    public function __construct(
        private readonly int $maxAttempts = 5,
        private readonly int $maxSeconds = 60,
    ) {
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException('maxAttempts must be at least 1.');
        }

        if ($maxSeconds < 1) {
            throw new \InvalidArgumentException('maxSeconds must be at least 1.');
        }
    }

    public function canAttempt(int $attemptsSoFar, float $elapsedSeconds): bool
    {
        return $attemptsSoFar < $this->maxAttempts
            && $elapsedSeconds < $this->maxSeconds;
    }

    public function getMaxAttempts(): int
    {
        return $this->maxAttempts;
    }

    public function getMaxSeconds(): int
    {
        return $this->maxSeconds;
    }
}
