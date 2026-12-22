<?php

namespace App\Command;

use App\Proxy\Refresh\ProxyRefreshRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:proxies:refresh',
    description: 'Run the proxy fetch, neutral check and willhaben verification stages in process',
)]
class RefreshProxiesCommand extends Command
{
    public function __construct(
        private readonly ProxyRefreshRunner $runner,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('skip-fetch', null, InputOption::VALUE_NONE, 'Skip downloading public proxy lists')
            ->addOption('skip-check', null, InputOption::VALUE_NONE, 'Skip neutral HTTPS CONNECT prefilter')
            ->addOption('skip-verify', null, InputOption::VALUE_NONE, 'Skip willhaben search/image verification');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $report = $this->runner->run(
                (bool) $input->getOption('skip-fetch'),
                (bool) $input->getOption('skip-check'),
                (bool) $input->getOption('skip-verify'),
            );
        } catch (\Throwable $exception) {
            $output->writeln('<error>'.$exception->getMessage().'</error>');

            return Command::FAILURE;
        }

        if ($report->fetch === null) {
            $output->writeln('Fetch: skipped');
        } else {
            $output->writeln(sprintf(
                'Fetch: %d unique across sources, %d new candidates',
                $report->fetch->uniqueCount,
                $report->fetch->newCount,
            ));
        }

        if ($report->check === null) {
            $output->writeln('Check: skipped');
        } else {
            $output->writeln(sprintf(
                'Check: tested %d/%d, success=%d network_error=%d blocked=%d target_error=%d',
                $report->check->tested,
                $report->check->selected,
                $report->check->successes,
                $report->check->networkErrors,
                $report->check->blocked,
                $report->check->targetErrors,
            ));
        }

        if ($report->verify === null) {
            $output->writeln('Verify: skipped');
        } else {
            $output->writeln(sprintf(
                'Verify: tested %d/%d, success=%d network_error=%d blocked=%d target_error=%d',
                $report->verify->tested,
                $report->verify->selected,
                $report->verify->successes,
                $report->verify->networkErrors,
                $report->verify->blocked,
                $report->verify->targetErrors,
            ));
        }

        $output->writeln('<info>Proxy refresh done</info>');

        return Command::SUCCESS;
    }
}
