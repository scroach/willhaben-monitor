<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

final class ProxyFetchReport
{
    /**
     * @param array<string, string> $sourceStatus
     * @param array<string, int>    $sourceCounts
     */
    public function __construct(
        public readonly array $sourceStatus,
        public readonly array $sourceCounts,
        public readonly int $uniqueCount,
        public readonly int $newCount,
        public readonly bool $dryRun,
    ) {
    }
}
