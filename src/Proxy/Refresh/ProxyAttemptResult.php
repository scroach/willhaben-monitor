<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

use App\Enum\ProxyOutcome;
use App\Enum\ProxyTarget;

final class ProxyAttemptResult
{
    public function __construct(
        public readonly ProxyTarget $target,
        public readonly ProxyOutcome $outcome,
        public readonly ?int $status,
        public readonly ?int $latencyMs,
        public readonly ?int $bytes,
    ) {
    }
}
