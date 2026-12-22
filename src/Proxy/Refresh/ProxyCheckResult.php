<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

use App\Enum\ProxyOutcome;

final class ProxyCheckResult
{
    public function __construct(
        public readonly string $proxyHost,
        public readonly ProxyOutcome $outcome,
        public readonly ?int $status,
        public readonly ?int $latencyMs,
        public readonly ?int $bytes,
        public readonly ?string $egressIp = null,
        public readonly ?string $error = null,
    ) {
    }
}
