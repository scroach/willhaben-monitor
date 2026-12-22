<?php

declare(strict_types=1);

namespace App\Proxy;

final class SystemRandomSource implements RandomSource
{
    public function nextFloat(): float
    {
        return random_int(0, PHP_INT_MAX) / (PHP_INT_MAX + 1);
    }
}
