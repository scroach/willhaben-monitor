<?php

declare(strict_types=1);

namespace App\Proxy\Refresh;

use App\Entity\ProxyAttempt;
use App\Enum\ProxyOutcome;
use App\Proxy\ProxyStateUpdater;
use App\Repository\ProxyStateRepository;
use Doctrine\ORM\EntityManagerInterface;

class ProxyVerifyStage
{
    private const FLUSH_BATCH_SIZE = 100;

    public function __construct(
        private readonly ProxyStateRepository $states,
        private readonly WillhabenProxyVerifier $verifier,
        private readonly EntityManagerInterface $entityManager,
        private readonly ProxyStateUpdater $updater,
    ) {
    }

    public function run(int $limit = 60, int $workers = 4, int $maxSeconds = 300): ProxyVerifyReport
    {
        $candidates = $this->states->findHealthyFreeForVerify($limit);
        if ($candidates === []) {
            return new ProxyVerifyReport(0, 0, 0, 0, 0, 0);
        }

        $byHost = [];
        foreach ($candidates as $candidate) {
            $host = $candidate->getProxyUrl();
            if ($host !== null) {
                $byHost[$host] = $candidate;
            }
        }

        $results = $this->verifier->verifyBatch(array_keys($byHost), $workers, $maxSeconds);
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

            foreach ($result->attempts as $attemptResult) {
                $attempt = (new ProxyAttempt())
                    ->setProxyHost($result->proxyHost)
                    ->setTarget($attemptResult->target)
                    ->setOutcome($attemptResult->outcome)
                    ->setLatencyMs($attemptResult->latencyMs)
                    ->setBytes($attemptResult->bytes);
                $this->entityManager->persist($attempt);
            }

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

        return new ProxyVerifyReport(
            count($candidates),
            count($results),
            $counts[ProxyOutcome::SUCCESS->value],
            $counts[ProxyOutcome::NETWORK_ERROR->value],
            $counts[ProxyOutcome::BLOCKED->value],
            $counts[ProxyOutcome::TARGET_ERROR->value],
        );
    }
}
