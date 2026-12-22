<?php

declare(strict_types=1);

namespace App\Proxy;

final class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }
}
