<?php

namespace App\Command;

use App\Proxy\Refresh\ProxyCheckStage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:proxies:check',
    description: 'Prefilter healthy free proxies via neutral HTTPS CONNECT to api.ipify.org',
)]
class CheckProxiesCommand extends Command
{
    public function __construct(
        private readonly ProxyCheckStage $checkStage,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum healthy candidates to check', '2000')
            ->addOption('concurrency', null, InputOption::VALUE_REQUIRED, 'Maximum concurrent proxy checks', '60')
            ->addOption('max-seconds', null, InputOption::VALUE_REQUIRED, 'Maximum wall-clock runtime in seconds (0 = unlimited)', '300');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $report = $this->checkStage->run(
                max(0, (int) $input->getOption('limit')),
                max(1, (int) $input->getOption('concurrency')),
                max(0, (int) $input->getOption('max-seconds')),
            );
        } catch (\Throwable $exception) {
            $output->writeln('<error>'.$exception->getMessage().'</error>');

            return Command::FAILURE;
        }

        if ($report->localEgressIp !== null) {
            $output->writeln('Local egress IP (neutral endpoint): '.$report->localEgressIp);
        }
        $output->writeln(sprintf(
            '<info>Checked %d/%d candidates: success=%d network_error=%d blocked=%d target_error=%d</info>',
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
