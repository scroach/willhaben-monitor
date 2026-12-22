<?php

namespace App\Command;

use App\Proxy\Refresh\ProxyVerifyStage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:proxies:verify',
    description: 'Verify healthy free proxies against willhaben search and cache.willhaben.at image',
)]
class VerifyProxiesCommand extends Command
{
    public function __construct(
        private readonly ProxyVerifyStage $verifyStage,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum healthy candidates to verify', '60')
            ->addOption('workers', null, InputOption::VALUE_REQUIRED, 'Maximum concurrent verifications', '4')
            ->addOption('max-seconds', null, InputOption::VALUE_REQUIRED, 'Maximum wall-clock runtime in seconds (0 = unlimited)', '300');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $report = $this->verifyStage->run(
                max(0, (int) $input->getOption('limit')),
                max(1, (int) $input->getOption('workers')),
                max(0, (int) $input->getOption('max-seconds')),
            );
        } catch (\Throwable $exception) {
            $output->writeln('<error>'.$exception->getMessage().'</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            '<info>Verified %d/%d candidates: success=%d network_error=%d blocked=%d target_error=%d</info>',
            $report->tested,
            $report->selected,
            $report->successes,
            $report->networkErrors,
            $report->blocked,
            $report->targetErrors,
        ));

        return Command::SUCCESS;
    }
}
