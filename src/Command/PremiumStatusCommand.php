<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\ProxyTarget;
use App\Proxy\PremiumBudgetGuard;
use App\Proxy\PremiumBudgetStatus;
use App\Proxy\PremiumProxySelector;
use App\Repository\PremiumProxyRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:proxies:premium:status',
    description: 'Show premium proxy budget usage (Europe/Vienna month) and enabled premium proxies',
)]
class PremiumStatusCommand extends Command
{
    public function __construct(
        private readonly PremiumBudgetGuard $budgetGuard,
        private readonly PremiumProxySelector $premiumSelector,
        private readonly PremiumProxyRepository $premiumProxies,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $budget = $this->budgetGuard->budget();
            $totalUsed = $this->budgetGuard->totalUsageThisMonth();
            $status = $this->budgetGuard->statusThisMonth();
            $searchUsed = $this->budgetGuard->shareUsageThisMonth(ProxyTarget::WILLHABEN_SEARCH);
            $imageUsed = $this->budgetGuard->shareUsageThisMonth(ProxyTarget::WILLHABEN_IMAGE);
            $proxies = $this->premiumProxies->findEnabled();
        } catch (\Throwable $exception) {
            $output->writeln('<error>'.$exception->getMessage().'</error>');

            return Command::FAILURE;
        }

        $output->writeln('Premium proxy enabled: '.($this->premiumSelector->isEnabled() ? 'yes' : 'no'));
        $output->writeln(sprintf(
            'Monthly usage (Europe/Vienna): %d / %d bytes (%.3f GB of %.3f GB)',
            $totalUsed,
            $budget->getMonthlyCapBytes(),
            $totalUsed / 1_000_000_000,
            $budget->getMonthlyCapBytes() / 1_000_000_000,
        ));
        $output->writeln(sprintf(
            'Warning threshold: %d bytes; status: %s',
            $budget->getWarningThresholdBytes(),
            $status->value,
        ));
        $output->writeln(sprintf(
            'Search share (%.0f%%): %d / %d bytes',
            $budget->getSearchShare() * 100,
            $searchUsed,
            $budget->shareBytesFor(ProxyTarget::WILLHABEN_SEARCH),
        ));
        $output->writeln(sprintf(
            'Image share (%.0f%%): %d / %d bytes',
            $budget->getImageShare() * 100,
            $imageUsed,
            $budget->shareBytesFor(ProxyTarget::WILLHABEN_IMAGE),
        ));
        $output->writeln(sprintf('Enabled premium proxies: %d', count($proxies)));
        foreach ($proxies as $proxy) {
            $output->writeln('  '.($proxy->getHostPort() ?? 'unknown'));
        }

        if ($status === PremiumBudgetStatus::WARNING || $status === PremiumBudgetStatus::EXHAUSTED) {
            $output->writeln(sprintf('<comment>Budget status is %s.</comment>', $status->value));
        }

        return Command::SUCCESS;
    }
}
