<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProxyAttempt;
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
}
