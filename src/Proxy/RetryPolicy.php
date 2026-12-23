<?php

declare(strict_types=1);

namespace App\Proxy;

use GuzzleHttp\Exception\ResponseException;

/**
 * Shared retry/backoff helper. 403/429 responses wait longer than other
 * failures; sleep and randomness are injectable so tests do not sleep.
 */
final class RetryPolicy
{
    /** @var \Closure(float): void */
    private readonly \Closure $sleeper;

    private readonly RandomSource $random;

    public function __construct(
        private readonly int $maxAttempts = 3,
        ?callable $sleep = null,
        ?RandomSource $random = null,
    ) {
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException('maxAttempts must be at least 1.');
        }

        $this->sleeper = $sleep !== null
            ? \Closure::fromCallable($sleep)
            : static function (float $seconds): void {
                usleep((int) round($seconds * 1_000_000));
            };
        $this->random = $random ?? new SystemRandomSource();
    }

    public function getMaxAttempts(): int
    {
        return $this->maxAttempts;
    }

    /**
     * @param callable(int): mixed $operation Receives the 1-based attempt number
     * @param callable(int, \Throwable, int): void $onFailure Called for every failed attempt
     * @param (callable(\Throwable): ?int)|null $statusExtractor
     */
    public function run(
        callable $operation,
        callable $onFailure,
        string $failureMessage = 'Retry attempts exhausted.',
        ?callable $statusExtractor = null,
    ): mixed {
        $statusExtractor ??= static function (\Throwable $exception): ?int {
            return $exception instanceof ResponseException
                ? $exception->getResponse()->getStatusCode()
                : null;
        };

        $lastException = null;

        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            try {
                return $operation($attempt);
            } catch (\Throwable $exception) {
                $lastException = $exception;
                $onFailure($attempt, $exception, $this->maxAttempts);

                if ($attempt < $this->maxAttempts) {
                    $this->sleep($this->delaySeconds($attempt, $statusExtractor($exception)));
                }
            }
        }

        throw new \RuntimeException($failureMessage, 0, $lastException);
    }

    public function delaySeconds(int $attempt, ?int $statusCode): float
    {
        return in_array($statusCode, [403, 429], true)
            ? 30 * $attempt
            : 5 * $attempt;
    }

    public function pause(float $minSeconds, float $maxSeconds): void
    {
        $minMicroseconds = (int) ($minSeconds * 1_000_000);
        $maxMicroseconds = (int) ($maxSeconds * 1_000_000);
        $microseconds = $maxMicroseconds > $minMicroseconds
            ? $minMicroseconds + (int) floor(($maxMicroseconds - $minMicroseconds) * $this->random->nextFloat())
            : $minMicroseconds;

        $this->sleep($microseconds / 1_000_000);
    }

    private function sleep(float $seconds): void
    {
        ($this->sleeper)($seconds);
    }
}
