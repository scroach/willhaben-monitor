<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

use App\Entity\ProxyRefreshRun;
use App\Proxy\Clock;
use App\Repository\ProxyRefreshRunRepository;

class ProxyRefreshRunner
{
    public function __construct(
        private readonly ProxyFetchStage $fetchStage,
        private readonly ProxyCheckStage $checkStage,
        private readonly ProxyVerifyStage $verifyStage,
        private readonly ?ProxyRefreshRunRepository $runs = null,
        private readonly ?Clock $clock = null,
    ) {
    }

    public function run(bool $skipFetch = false, bool $skipCheck = false, bool $skipVerify = false): ProxyRefreshReport
    {
        $run = $this->startRun();

        try {
            $fetch = $skipFetch ? null : $this->fetchStage->run();
            $check = $skipCheck ? null : $this->checkStage->run();
            $verify = $skipVerify ? null : $this->verifyStage->run();

            $report = new ProxyRefreshReport($fetch, $check, $verify);
            $this->finishRun($run, ProxyRefreshRun::STATUS_SUCCESS, $report, null);

            return $report;
        } catch (\Throwable $exception) {
            $this->finishRun($run, ProxyRefreshRun::STATUS_FAILED, null, $exception->getMessage());

            throw $exception;
        }
    }

    private function startRun(): ?ProxyRefreshRun
    {
        if ($this->runs === null) {
            return null;
        }

        $run = new ProxyRefreshRun($this->now());
        $this->runs->save($run, true);

        return $run;
    }

    private function finishRun(?ProxyRefreshRun $run, string $status, ?ProxyRefreshReport $report, ?string $error): void
    {
        if ($run === null || $this->runs === null) {
            return;
        }

        $run
            ->setStatus($status)
            ->setFinishedAt($this->now())
            ->setFetchedCount($report?->fetch?->newCount ?? 0)
            ->setCheckedCount($report?->check?->tested ?? 0)
            ->setVerifiedCount($report?->verify?->tested ?? 0)
            ->setError($error !== null ? substr($error, 0, 1000) : null);

        $this->runs->save($run, true);
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }
}
