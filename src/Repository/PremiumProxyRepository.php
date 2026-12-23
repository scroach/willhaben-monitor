<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PremiumProxy;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PremiumProxy>
 *
 * @method PremiumProxy|null find($id, $lockMode = null, $lockVersion = null)
 * @method PremiumProxy|null findOneBy(array $criteria, array $orderBy = null)
 * @method PremiumProxy[]    findAll()
 * @method PremiumProxy[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class PremiumProxyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PremiumProxy::class);
    }

    public function save(PremiumProxy $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(PremiumProxy $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * @return PremiumProxy[]
     */
    public function findEnabled(): array
    {
        return $this->findBy(['enabled' => true], ['id' => 'ASC']);
    }
}
