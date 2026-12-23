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
