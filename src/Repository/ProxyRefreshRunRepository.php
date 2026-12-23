<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProxyRefreshRun;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProxyRefreshRun>
 *
 * @method ProxyRefreshRun|null find($id, $lockMode = null, $lockVersion = null)
 * @method ProxyRefreshRun|null findOneBy(array $criteria, array $orderBy = null)
 * @method ProxyRefreshRun[]    findAll()
 * @method ProxyRefreshRun[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ProxyRefreshRunRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProxyRefreshRun::class);
    }

    public function save(ProxyRefreshRun $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function findLatest(): ?ProxyRefreshRun
    {
        return $this->findOneBy([], ['startedAt' => 'DESC', 'id' => 'DESC']);
    }
}
