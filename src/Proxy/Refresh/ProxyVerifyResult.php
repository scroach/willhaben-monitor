<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

use App\Enum\ProxyOutcome;

final class ProxyVerifyResult
{
    /**
     * @param list<ProxyAttemptResult> $attempts
     */
    public function __construct(
        public readonly string $proxyHost,
        public readonly ProxyOutcome $outcome,
        public readonly array $attempts,
        public readonly ?string $imageUrl = null,
        public readonly ?string $error = null,
        public readonly ?int $latencyMs = null,
        public readonly bool $searchOk = false,
        public readonly bool $imageOk = false,
    ) {
    }
}
