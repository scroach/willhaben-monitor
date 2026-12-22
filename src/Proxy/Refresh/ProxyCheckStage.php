<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

use App\Entity\ProxyAttempt;
use App\Enum\ProxyOutcome;
use App\Enum\ProxyTarget;
use App\Proxy\ProxyStateUpdater;
use App\Repository\ProxyStateRepository;
use Doctrine\ORM\EntityManagerInterface;

class ProxyCheckStage
{
    private const FLUSH_BATCH_SIZE = 200;

    public function __construct(
        private readonly ProxyStateRepository $states,
        private readonly NeutralProxyChecker $checker,
        private readonly EntityManagerInterface $entityManager,
        private readonly ProxyStateUpdater $updater,
    ) {
    }

    public function run(int $limit = 2000, int $concurrency = 60, int $maxSeconds = 300): ProxyCheckReport
    {
        $candidates = $this->states->findHealthyFreeForCheck($limit);
        if ($candidates === []) {
            return new ProxyCheckReport(0, 0, 0, 0, 0, 0);
        }

        $localIp = $this->checker->discoverLocalEgressIp();

        $byHost = [];
        foreach ($candidates as $candidate) {
            $host = $candidate->getProxyUrl();
            if ($host !== null) {
                $byHost[$host] = $candidate;
            }
        }

        $results = $this->checker->checkBatch(array_keys($byHost), $localIp, $concurrency, $maxSeconds);
        $now = new \DateTimeImmutable();
        $counts = [
            ProxyOutcome::SUCCESS->value => 0,
            ProxyOutcome::NETWORK_ERROR->value => 0,
            ProxyOutcome::BLOCKED->value => 0,
            ProxyOutcome::TARGET_ERROR->value => 0,
        ];
        $pending = 0;

        foreach ($results as $result) {
            $state = $byHost[$result->proxyHost] ?? null;
            if ($state === null) {
                continue;
            }

            $attempt = (new ProxyAttempt())
                ->setProxyHost($result->proxyHost)
                ->setTarget(ProxyTarget::NEUTRAL)
                ->setOutcome($result->outcome)
                ->setLatencyMs($result->latencyMs)
                ->setBytes($result->bytes);
            $this->entityManager->persist($attempt);

            $this->updater->apply(
                $state,
                $result->outcome,
                $now,
                $result->latencyMs !== null ? (float) $result->latencyMs : null,
            );

            $counts[$result->outcome->value]++;
            if (++$pending >= self::FLUSH_BATCH_SIZE) {
                $this->entityManager->flush();
                $pending = 0;
            }
        }

        if ($pending > 0) {
            $this->entityManager->flush();
        }

        return new ProxyCheckReport(
            count($candidates),
            count($results),
            $counts[ProxyOutcome::SUCCESS->value],
            $counts[ProxyOutcome::NETWORK_ERROR->value],
            $counts[ProxyOutcome::BLOCKED->value],
            $counts[ProxyOutcome::TARGET_ERROR->value],
            $localIp,
        );
    }
}
