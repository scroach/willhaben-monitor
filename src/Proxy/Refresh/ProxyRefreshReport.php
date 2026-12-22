<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

final class ProxyRefreshReport
{
    public function __construct(
        public readonly ?ProxyFetchReport $fetch = null,
        public readonly ?ProxyCheckReport $check = null,
        public readonly ?ProxyVerifyReport $verify = null,
    ) {
    }
}
