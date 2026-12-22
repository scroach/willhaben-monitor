<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

final class ProxyCheckReport
{
    public function __construct(
        public readonly int $selected,
        public readonly int $tested,
        public readonly int $successes,
        public readonly int $networkErrors,
        public readonly int $blocked,
        public readonly int $targetErrors,
        public readonly ?string $localEgressIp = null,
    ) {
    }
}
