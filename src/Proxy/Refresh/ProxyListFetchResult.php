<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

final class ProxyListFetchResult
{
    /**
     * @param array<string, list<string>> $entriesBySource
     * @param array<string, string>       $sourceStatus
     * @param array<string, string>       $candidates      host:port => first source name
     */
    public function __construct(
        public readonly array $entriesBySource,
        public readonly array $sourceStatus,
        public readonly array $candidates,
    ) {
    }
}
