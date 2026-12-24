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

    /** Whether this person's tenancy of their current object was ever asked about or confirmed. */
    public function wasRechecked(TelegramUser $person): bool
    {
        return $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.person = :p')->setParameter('p', $person)
            ->andWhere('r.account = :a')->setParameter('a', $person->getAccount())
            ->andWhere('r.status IN (:s)')->setParameter('s', [TenantRequest::PENDING, TenantRequest::CONFIRMED])
            ->getQuery()->getSingleScalarResult() > 0;
    }

    /** @return TenantRequest[] pending, asked at or before $before */
    public function askedBefore(string $kind, \DateTimeInterface $before): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.kind = :k')->setParameter('k', $kind)
            ->andWhere('r.status = :s')->setParameter('s', TenantRequest::PENDING)
            ->andWhere('r.asked_at IS NOT NULL AND r.asked_at <= :b')->setParameter('b', $before)
            ->andWhere('r.reported_at IS NULL')
            ->orderBy('r.id', 'ASC')
            ->getQuery()->getResult();
    }
}
