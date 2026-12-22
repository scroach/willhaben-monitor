<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

use App\Entity\ProxyState;
use App\Enum\ProxyHealth;
use App\Enum\ProxyTier;
use App\Repository\ProxyStateRepository;
use Doctrine\ORM\EntityManagerInterface;

class ProxyFetchStage
{
    private const FLUSH_BATCH_SIZE = 500;

    public function __construct(
        private readonly ProxyListFetcher $fetcher,
        private readonly ProxyStateRepository $states,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function run(bool $dryRun = false): ProxyFetchReport
    {
        $fetchResult = $this->fetcher->fetch();
        $existing = $this->states->findExistingProxyUrls();

        $sourceCounts = [];
        foreach ($fetchResult->entriesBySource as $name => $entries) {
            $sourceCounts[$name] = count($entries);
        }

        $newCount = 0;
        $pending = 0;
        foreach ($fetchResult->candidates as $proxyUrl => $source) {
            if (isset($existing[$proxyUrl])) {
                continue;
            }

            $newCount++;
            if ($dryRun) {
                continue;
            }

            $state = (new ProxyState())
                ->setProxyUrl($proxyUrl)
                ->setTier(ProxyTier::FREE)
                ->setSource($source)
                ->setState(ProxyHealth::HEALTHY);
            $this->entityManager->persist($state);

            if (++$pending >= self::FLUSH_BATCH_SIZE) {
                $this->entityManager->flush();
                $pending = 0;
            }
        }

        if (!$dryRun && $pending > 0) {
            $this->entityManager->flush();
        }

        return new ProxyFetchReport(
            $fetchResult->sourceStatus,
            $sourceCounts,
            count($fetchResult->candidates),
            $newCount,
            $dryRun,
        );
    }
}
