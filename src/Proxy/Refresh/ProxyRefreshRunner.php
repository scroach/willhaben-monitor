<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

class ProxyRefreshRunner
{
    public function __construct(
        private readonly ProxyFetchStage $fetchStage,
        private readonly ProxyCheckStage $checkStage,
        private readonly ProxyVerifyStage $verifyStage,
    ) {
    }

    public function run(bool $skipFetch = false, bool $skipCheck = false, bool $skipVerify = false): ProxyRefreshReport
    {
        $fetch = $skipFetch ? null : $this->fetchStage->run();
        $check = $skipCheck ? null : $this->checkStage->run();
        $verify = $skipVerify ? null : $this->verifyStage->run();

        return new ProxyRefreshReport($fetch, $check, $verify);
    }
}
