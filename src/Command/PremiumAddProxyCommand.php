<?php

namespace App\Command;

use App\Proxy\PremiumProxyRegistrar;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:proxies:premium:add',
    description: 'Add or update a premium proxy row (URL is encrypted at rest with PREMIUM_PROXY_KEY)',
)]
class PremiumAddProxyCommand extends Command
{
    public function __construct(
        private readonly PremiumProxyRegistrar $registrar,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('url', InputArgument::REQUIRED, 'Proxy URL as [scheme://]user:password@host:port (scheme defaults to http://); credentials are encrypted at rest')
            ->addOption('host-port', null, InputOption::VALUE_REQUIRED, 'Normalized host:port key (defaults to host:port parsed from the URL)')
            ->addOption('label', null, InputOption::VALUE_REQUIRED, 'Optional label')
            ->addOption('disabled', null, InputOption::VALUE_NONE, 'Store the proxy disabled');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $url = trim((string) $input->getArgument('url'));
        $hostPort = $input->getOption('host-port');

        try {
            $proxy = $this->registrar->add(
                $url,
                $input->getOption('label') !== null ? (string) $input->getOption('label') : null,
                !$input->getOption('disabled'),
                $hostPort !== null ? (string) $hostPort : null,
            );
        } catch (\Throwable $exception) {
            $output->writeln('<error>Unable to save premium proxy: '.$exception->getMessage().'</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            '<info>Saved premium proxy %s (id=%s, enabled=%s)</info>',
            $proxy->getHostPort(),
            $proxy->getId() !== null ? (string) $proxy->getId() : 'new',
            $proxy->isEnabled() ? 'yes' : 'no',
        ));

        return Command::SUCCESS;
    }
}
