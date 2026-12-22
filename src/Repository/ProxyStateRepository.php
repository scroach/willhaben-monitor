<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProxyState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProxyState>
 *
 * @method ProxyState|null find($id, $lockMode = null, $lockVersion = null)
 * @method ProxyState|null findOneBy(array $criteria, array $orderBy = null)
 * @method ProxyState[]    findAll()
 * @method ProxyState[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ProxyStateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProxyState::class);
    }

    public function save(ProxyState $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(ProxyState $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
