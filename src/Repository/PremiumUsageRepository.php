<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PremiumUsage;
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
}
