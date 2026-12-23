<?php

declare(strict_types=1);

namespace App\Tests\Proxy\Refresh;

use App\Command\RefreshProxiesCommand;
use App\Entity\ProxyRefreshRun;
use App\Proxy\Refresh\ProxyCheckReport;
use App\Proxy\Refresh\ProxyCheckStage;
use App\Proxy\Refresh\ProxyFetchReport;
use App\Proxy\Refresh\ProxyFetchStage;
use App\Proxy\Refresh\ProxyRefreshReport;
use App\Proxy\Refresh\ProxyRefreshRunner;
use App\Proxy\Refresh\ProxyVerifyReport;
use App\Proxy\Refresh\ProxyVerifyStage;
use App\Repository\ProxyRefreshRunRepository;
use App\Tests\Proxy\FixedClock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ProxyRefreshRunnerTest extends TestCase
{
    public function testRunsAllStagesInOrderByDefault(): void
    {
        $order = [];
        $fetch = $this->createStub(ProxyFetchStage::class);
        $fetch->method('run')->willReturnCallback(function () use (&$order): ProxyFetchReport {
            $order[] = 'fetch';

            return new ProxyFetchReport([], [], 0, 0, false);
        });
        $check = $this->createStub(ProxyCheckStage::class);
        $check->method('run')->willReturnCallback(function () use (&$order): ProxyCheckReport {
            $order[] = 'check';

            return new ProxyCheckReport(0, 0, 0, 0, 0, 0);
        });
        $verify = $this->createStub(ProxyVerifyStage::class);
        $verify->method('run')->willReturnCallback(function () use (&$order): ProxyVerifyReport {
            $order[] = 'verify';

            return new ProxyVerifyReport(0, 0, 0, 0, 0, 0);
        });

        $runner = new ProxyRefreshRunner($fetch, $check, $verify);
        $report = $runner->run();

        $this->assertSame(['fetch', 'check', 'verify'], $order);
        $this->assertNotNull($report->fetch);
        $this->assertNotNull($report->check);
        $this->assertNotNull($report->verify);
    }

    public function testSkipFlagsSkipStages(): void
    {
        $fetch = $this->createMock(ProxyFetchStage::class);
        $fetch->expects($this->never())->method('run');
        $check = $this->createStub(ProxyCheckStage::class);
        $check->method('run')->willReturn(new ProxyCheckReport(0, 0, 0, 0, 0, 0));
        $verify = $this->createMock(ProxyVerifyStage::class);
        $verify->expects($this->never())->method('run');

        $runner = new ProxyRefreshRunner($fetch, $check, $verify);
        $report = $runner->run(true, false, true);

        $this->assertNull($report->fetch);
        $this->assertNotNull($report->check);
        $this->assertNull($report->verify);
    }

    public function testCommandPassesSkipFlagsToRunner(): void
    {
        $runner = $this->createMock(ProxyRefreshRunner::class);
        $runner->expects($this->once())
            ->method('run')
            ->with(true, false, true)
            ->willReturn(new ProxyRefreshReport());

        $tester = new CommandTester(new RefreshProxiesCommand($runner));
        $exitCode = $tester->execute(['--skip-fetch' => true, '--skip-verify' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Fetch: skipped', $tester->getDisplay());
        $this->assertStringContainsString('Verify: skipped', $tester->getDisplay());
    }

    public function testPersistsRefreshRunRecord(): void
    {
        $fetch = $this->createStub(ProxyFetchStage::class);
        $fetch->method('run')->willReturn(new ProxyFetchReport([], [], 12, 5, false));
        $check = $this->createStub(ProxyCheckStage::class);
        $check->method('run')->willReturn(new ProxyCheckReport(12, 10, 4, 3, 2, 1));
        $verify = $this->createStub(ProxyVerifyStage::class);
        $verify->method('run')->willReturn(new ProxyVerifyReport(5, 4, 2, 1, 1, 0));

        $saved = new \ArrayObject();
        $runs = $this->createStub(ProxyRefreshRunRepository::class);
        $runs->method('save')->willReturnCallback(
            static function (ProxyRefreshRun $run, bool $flush = false) use ($saved): void {
                $saved[] = $run;
            },
        );
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-23 02:00:00', new \DateTimeZone('UTC')));

        $runner = new ProxyRefreshRunner($fetch, $check, $verify, $runs, $clock);
        $runner->run();

        $this->assertCount(2, $saved);
        $run = $saved[1];
        $this->assertSame(ProxyRefreshRun::STATUS_SUCCESS, $run->getStatus());
        $this->assertSame(5, $run->getFetchedCount());
        $this->assertSame(10, $run->getCheckedCount());
        $this->assertSame(4, $run->getVerifiedCount());
        $this->assertNull($run->getError());
        $this->assertNotNull($run->getFinishedAt());
    }

    public function testPersistsFailedRefreshRunOnException(): void
    {
        $fetch = $this->createStub(ProxyFetchStage::class);
        $fetch->method('run')->willThrowException(new \RuntimeException('fetch failed'));
        $check = $this->createStub(ProxyCheckStage::class);
        $verify = $this->createStub(ProxyVerifyStage::class);

        $saved = new \ArrayObject();
        $runs = $this->createStub(ProxyRefreshRunRepository::class);
        $runs->method('save')->willReturnCallback(
            static function (ProxyRefreshRun $run, bool $flush = false) use ($saved): void {
                $saved[] = $run;
            },
        );
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-23 02:00:00', new \DateTimeZone('UTC')));

        $runner = new ProxyRefreshRunner($fetch, $check, $verify, $runs, $clock);

        try {
            $runner->run();
            $this->fail('Expected refresh failure to be rethrown.');
        } catch (\RuntimeException) {
        }

        $this->assertCount(2, $saved);
        $this->assertSame(ProxyRefreshRun::STATUS_FAILED, $saved[1]->getStatus());
        $this->assertSame('fetch failed', $saved[1]->getError());
    }
}
