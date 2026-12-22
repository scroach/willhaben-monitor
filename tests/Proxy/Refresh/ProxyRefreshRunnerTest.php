<?php

declare(strict_types=1);

namespace App\Tests\Proxy\Refresh;

use App\Command\RefreshProxiesCommand;
use App\Proxy\Refresh\ProxyCheckReport;
use App\Proxy\Refresh\ProxyCheckStage;
use App\Proxy\Refresh\ProxyFetchReport;
use App\Proxy\Refresh\ProxyFetchStage;
use App\Proxy\Refresh\ProxyRefreshReport;
use App\Proxy\Refresh\ProxyRefreshRunner;
use App\Proxy\Refresh\ProxyVerifyReport;
use App\Proxy\Refresh\ProxyVerifyStage;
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
}
