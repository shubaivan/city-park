<?php

namespace App\Repository;

use App\Entity\PersonDocument;
use App\Entity\TelegramUser;
use App\Entity\TenantRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PersonDocument> */
class PersonDocumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PersonDocument::class);
    }

    /** @return PersonDocument[] newest first */
    public function forPerson(TelegramUser $person): array
    {
        return $this->findBy(['person' => $person], ['uploaded_at' => 'DESC', 'id' => 'DESC']);
    }

    /**
     * People who hold documents but are linked to no object and wait on no owner request,
     * whose newest document is older than $uploadedBefore (somebody being identified right
     * now has a passport before the link).
     *
     * @return TelegramUser[]
     */
    public function unlinkedHolders(\DateTimeInterface $uploadedBefore): array
    {
        $em = $this->getEntityManager();
        $pending = $em->createQueryBuilder()
            ->select('1')->from(TenantRequest::class, 'r')
            ->andWhere('r.person = u')->andWhere('r.status = :pending');

        return $em->createQueryBuilder()
            ->select('u')->from(TelegramUser::class, 'u')
            ->andWhere('u.account IS NULL')
            ->andWhere('EXISTS (SELECT 1 FROM ' . PersonDocument::class . ' d WHERE d.person = u)')
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . PersonDocument::class . ' n WHERE n.person = u AND n.uploaded_at > :before)')
            ->andWhere('NOT EXISTS (' . $pending->getDQL() . ')')
            ->setParameter('pending', TenantRequest::PENDING)
            ->setParameter('before', $uploadedBefore)
            ->orderBy('u.id', 'ASC')
            ->getQuery()->getResult();
    }
}
