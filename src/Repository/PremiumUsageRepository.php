<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PremiumUsage;
use App\Enum\ProxyTarget;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PremiumUsage>
 *
 * @method PremiumUsage|null find($id, $lockMode = null, $lockVersion = null)
 * @method PremiumUsage|null findOneBy(array $criteria, array $orderBy = null)
 * @method PremiumUsage[]    findAll()
 * @method PremiumUsage[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class PremiumUsageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PremiumUsage::class);
    }

    public function save(PremiumUsage $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(PremiumUsage $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * @return array<string, int> summed bytes keyed by ProxyTarget value since $from
     */
    public function sumBytesByTargetSince(\DateTimeImmutable $from): array
    {
        $rows = $this->createQueryBuilder('u')
            ->select('u.target AS target', 'SUM(u.bytes) AS total')
            ->where('u.createdAt >= :from')
            ->setParameter('from', $from)
            ->groupBy('u.target')
            ->getQuery()
            ->getArrayResult();

        $usage = [];
        foreach ($rows as $row) {
            $target = $row['target'] ?? null;
            $key = $target instanceof ProxyTarget ? $target->value : (string) $target;
            if ($key === '') {
                continue;
            }
            $usage[$key] = (int) ($row['total'] ?? 0);
        }

        return $usage;
    }
}
