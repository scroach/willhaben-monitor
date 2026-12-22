<?php

namespace App\Command;

use App\Proxy\Refresh\ProxyFetchStage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:proxies:fetch',
    description: 'Fetch public free proxy lists and store new candidates in proxy_state',
)]
class FetchProxiesCommand extends Command
{
    public function __construct(
        private readonly ProxyFetchStage $fetchStage,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Fetch and parse lists without writing to the database');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $report = $this->fetchStage->run((bool) $input->getOption('dry-run'));
        } catch (\Throwable $exception) {
            $output->writeln('<error>'.$exception->getMessage().'</error>');

            return Command::FAILURE;
        }

        foreach ($report->sourceStatus as $name => $status) {
            $output->writeln(sprintf(
                '%s: %s, %d unique entries',
                $name,
                $status,
                $report->sourceCounts[$name] ?? 0,
            ));
        }

        if ($report->dryRun) {
            $output->writeln(sprintf(
                '<info>Would insert %d new candidates (%d unique across sources) [dry-run]</info>',
                $report->newCount,
                $report->uniqueCount,
            ));
        } else {
            $output->writeln(sprintf(
                '<info>Inserted %d new candidates (%d unique across sources)</info>',
                $report->newCount,
                $report->uniqueCount,
            ));
        }

        return Command::SUCCESS;
    }
}
