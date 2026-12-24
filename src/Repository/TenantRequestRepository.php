<?php

namespace App\Repository;

use App\Entity\TelegramUser;
use App\Entity\TenantRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<TenantRequest> */
class TenantRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TenantRequest::class);
    }

    public function pendingFor(TelegramUser $person): ?TenantRequest
    {
        return $this->findOneBy(['person' => $person, 'status' => TenantRequest::PENDING]);
    }

    /** Whether the owner was ever asked about this person on their current object, whatever the answer. */
    public function wasRechecked(TelegramUser $person): bool
    {
        return $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.person = :p')->setParameter('p', $person)
            ->andWhere('r.account = :a')->setParameter('a', $person->getAccount())
            ->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * @param string[] $kinds
     *
     * @return TenantRequest[] pending, asked at or before $before
     */
    public function askedBefore(array $kinds, \DateTimeInterface $before): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.kind IN (:k)')->setParameter('k', $kinds)
            ->andWhere('r.status = :s')->setParameter('s', TenantRequest::PENDING)
            ->andWhere('r.asked_at IS NOT NULL AND r.asked_at <= :b')->setParameter('b', $before)
            ->andWhere('r.reported_at IS NULL')
            ->orderBy('r.id', 'ASC')
            ->getQuery()->getResult();
    }
}
