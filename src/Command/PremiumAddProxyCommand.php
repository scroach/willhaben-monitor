<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\PremiumProxy;
use App\Repository\PremiumProxyRepository;
use App\Service\SecretBox;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'app:proxies:premium:add',
    description: 'Add or update a premium proxy row (URL is encrypted at rest with PREMIUM_PROXY_KEY)',
)]
class PremiumAddProxyCommand extends Command
{
    public function __construct(
        private readonly PremiumProxyRepository $proxies,
        #[Autowire(lazy: true)]
        private readonly SecretBox $secretBox,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('url', InputArgument::REQUIRED, 'Full proxy URL including scheme; credentials are encrypted at rest')
            ->addOption('host-port', null, InputOption::VALUE_REQUIRED, 'Normalized host:port key (defaults to host:port parsed from the URL)')
            ->addOption('label', null, InputOption::VALUE_REQUIRED, 'Optional label')
            ->addOption('disabled', null, InputOption::VALUE_NONE, 'Store the proxy disabled');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $url = trim((string) $input->getArgument('url'));
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host']) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            $output->writeln('<error>URL must be an http:// or https:// proxy URL with a host.</error>');

            return Command::FAILURE;
        }

        $hostPort = trim((string) ($input->getOption('host-port') ?? ''));
        if ($hostPort === '') {
            if (!isset($parts['port'])) {
                $output->writeln('<error>Proxy URL must include an explicit port or pass --host-port.</error>');

                return Command::FAILURE;
            }
            $hostPort = $parts['host'].':'.$parts['port'];
        }

        try {
            $proxy = $this->proxies->findOneBy(['hostPort' => $hostPort]) ?? new PremiumProxy();
            $proxy
                ->setHostPort($hostPort)
                ->setLabel($input->getOption('label') !== null ? (string) $input->getOption('label') : $proxy->getLabel())
                ->setEncryptedUrl($this->secretBox->encrypt($url))
                ->setEnabled(!$input->getOption('disabled'));
            $this->proxies->save($proxy, true);
        } catch (\Throwable $exception) {
            $output->writeln('<error>Unable to save premium proxy: '.$exception->getMessage().'</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            '<info>Saved premium proxy %s (id=%s, enabled=%s)</info>',
            $hostPort,
            $proxy->getId() !== null ? (string) $proxy->getId() : 'new',
            $proxy->isEnabled() ? 'yes' : 'no',
        ));

        return Command::SUCCESS;
    }
}
