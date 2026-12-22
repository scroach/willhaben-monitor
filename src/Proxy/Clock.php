<?php

declare(strict_types=1);

namespace App\Proxy;

/**
 * Injectable clock so cooldown checks and attempts are deterministic in tests.
 */
interface Clock
{
    public function now(): \DateTimeImmutable;
}
