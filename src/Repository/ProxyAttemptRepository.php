<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProxyAttempt;
use App\Enum\ProxyOutcome;
use App\Enum\ProxyTarget;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProxyAttempt>
 *
 * @method ProxyAttempt|null find($id, $lockMode = null, $lockVersion = null)
 * @method ProxyAttempt|null findOneBy(array $criteria, array $orderBy = null)
 * @method ProxyAttempt[]    findAll()
 * @method ProxyAttempt[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ProxyAttemptRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProxyAttempt::class);
    }

    public function save(ProxyAttempt $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(ProxyAttempt $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Aggregates non-neutral attempts since $from by target.
     *
     * @return list<array{target: string, total: int, successCount: int, avgLatencyMs: ?float}>
     */
    public function aggregateByTargetSince(\DateTimeImmutable $from): array
    {
        $rows = $this->createQueryBuilder('a')
            ->select(
                'a.target AS target',
                'COUNT(a.id) AS total',
                'SUM(CASE WHEN a.outcome = :success THEN 1 ELSE 0 END) AS successCount',
                'AVG(a.latencyMs) AS avgLatencyMs',
            )
            ->where('a.createdAt >= :from')
            ->andWhere('a.target != :neutral')
            ->setParameter('from', $from)
            ->setParameter('neutral', ProxyTarget::NEUTRAL->value)
            ->setParameter('success', ProxyOutcome::SUCCESS->value)
            ->groupBy('a.target')
            ->getQuery()
            ->getArrayResult();

        return array_map(static function (array $row): array {
            $target = $row['target'] ?? null;
            $targetValue = $target instanceof ProxyTarget ? $target->value : (string) $target;

            return [
                'target' => $targetValue,
                'total' => (int) ($row['total'] ?? 0),
                'successCount' => (int) ($row['successCount'] ?? 0),
                'avgLatencyMs' => isset($row['avgLatencyMs']) ? (float) $row['avgLatencyMs'] : null,
            ];
        }, $rows);
    }

    /**
     * Aggregates attempts since $from by proxy host, ordered by attempt count.
     *
     * @return list<array{proxyHost: string, total: int, successCount: int, avgLatencyMs: ?float}>
     */
    public function aggregateByProxySince(\DateTimeImmutable $from, int $limit = 20): array
    {
        if ($limit <= 0) {
            return [];
        }

        $rows = $this->createQueryBuilder('a')
            ->select(
                'a.proxyHost AS proxyHost',
                'COUNT(a.id) AS total',
                'SUM(CASE WHEN a.outcome = :success THEN 1 ELSE 0 END) AS successCount',
                'AVG(a.latencyMs) AS avgLatencyMs',
            )
            ->where('a.createdAt >= :from')
            ->setParameter('from', $from)
            ->setParameter('success', ProxyOutcome::SUCCESS->value)
            ->groupBy('a.proxyHost')
            ->orderBy('total', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'proxyHost' => (string) ($row['proxyHost'] ?? ''),
            'total' => (int) ($row['total'] ?? 0),
            'successCount' => (int) ($row['successCount'] ?? 0),
            'avgLatencyMs' => isset($row['avgLatencyMs']) ? (float) $row['avgLatencyMs'] : null,
        ], $rows);
    }

    /**
     * Bytes from the most recent successful attempts for the given target group.
     *
     * @param ProxyTarget[] $targets
     *
     * @return int[]
     */
    public function findRecentSuccessfulBytes(array $targets, int $limit = 20): array
    {
        if ($targets === [] || $limit <= 0) {
            return [];
        }

        $rows = $this->createQueryBuilder('a')
            ->select('a.bytes')
            ->where('a.target IN (:targets)')
            ->andWhere('a.outcome = :outcome')
            ->andWhere('a.bytes IS NOT NULL')
            ->setParameter('targets', array_map(static fn (ProxyTarget $target): string => $target->value, $targets))
            ->setParameter('outcome', ProxyOutcome::SUCCESS)
            ->orderBy('a.createdAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map('intval', $rows);
    }
}
