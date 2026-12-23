<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProxyState;
use App\Enum\ProxyHealth;
use App\Enum\ProxyTier;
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

    /**
     * @return array<string, true>
     */
    public function findExistingProxyUrls(): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p.proxyUrl')
            ->where('p.proxyUrl IS NOT NULL')
            ->getQuery()
            ->getSingleColumnResult();

        return array_fill_keys($rows, true);
    }

    /**
     * Free proxy rows eligible for routing; excludes the synthetic "direct" cooldown row.
     *
     * @return ProxyState[]
     */
    public function findFreeForRouting(): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.tier = :tier')
            ->andWhere('p.proxyUrl != :direct')
            ->setParameter('tier', ProxyTier::FREE)
            ->setParameter('direct', ProxyState::DIRECT_KEY)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return array<string, int> free pool counts keyed by ProxyHealth value, excluding the synthetic direct row
     */
    public function countFreeByState(): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p.state AS state', 'COUNT(p.id) AS total')
            ->andWhere('p.tier = :tier')
            ->andWhere('p.proxyUrl != :direct')
            ->setParameter('tier', ProxyTier::FREE)
            ->setParameter('direct', ProxyState::DIRECT_KEY)
            ->groupBy('p.state')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $state = $row['state'] ?? null;
            $key = $state instanceof ProxyHealth ? $state->value : (string) $state;
            if ($key === '') {
                continue;
            }
            $counts[$key] = (int) ($row['total'] ?? 0);
        }

        return $counts;
    }

    /**
     * Free proxies currently in cooldown with time remaining.
     *
     * @return ProxyState[]
     */
    public function findCoolingFree(\DateTimeImmutable $now): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.state = :state')
            ->andWhere('p.tier = :tier')
            ->andWhere('p.proxyUrl != :direct')
            ->andWhere('p.cooldownUntil > :now')
            ->setParameter('state', ProxyHealth::COOLING)
            ->setParameter('tier', ProxyTier::FREE)
            ->setParameter('direct', ProxyState::DIRECT_KEY)
            ->setParameter('now', $now)
            ->orderBy('p.cooldownUntil', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return array<string, ProxyState> keyed by proxyUrl
     */
    public function findIndexedByProxyUrl(): array
    {
        $indexed = [];
        foreach ($this->findAll() as $state) {
            $url = $state->getProxyUrl();
            if ($url !== null) {
                $indexed[$url] = $state;
            }
        }

        return $indexed;
    }

    public function findDirectState(): ?ProxyState
    {
        return $this->findOneBy(['proxyUrl' => ProxyState::DIRECT_KEY]);
    }

    /**
     * New candidates first, then the least recently used healthy free proxies.
     *
     * @return ProxyState[]
     */
    public function findHealthyFreeForCheck(int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        $base = $this->createQueryBuilder('p')
            ->andWhere('p.state = :state')
            ->andWhere('p.tier = :tier')
            ->andWhere('p.proxyUrl != :direct')
            ->setParameter('state', ProxyHealth::HEALTHY)
            ->setParameter('tier', ProxyTier::FREE)
            ->setParameter('direct', ProxyState::DIRECT_KEY);

        $new = (clone $base)
            ->andWhere('p.lastUsedAt IS NULL')
            ->orderBy('p.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        $remaining = $limit - count($new);
        if ($remaining <= 0) {
            return $new;
        }

        $used = $base
            ->andWhere('p.lastUsedAt IS NOT NULL')
            ->orderBy('p.lastUsedAt', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->setMaxResults($remaining)
            ->getQuery()
            ->getResult();

        return array_merge($new, $used);
    }

    /**
     * Most recently checked healthy free proxies first, fastest EWMA latency next.
     *
     * @return ProxyState[]
     */
    public function findHealthyFreeForVerify(int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        return $this->createQueryBuilder('p')
            ->andWhere('p.state = :state')
            ->andWhere('p.tier = :tier')
            ->andWhere('p.proxyUrl != :direct')
            ->setParameter('state', ProxyHealth::HEALTHY)
            ->setParameter('tier', ProxyTier::FREE)
            ->setParameter('direct', ProxyState::DIRECT_KEY)
            ->orderBy('p.lastUsedAt', 'DESC')
            ->addOrderBy('p.ewmaLatencyMs', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
