<?php

namespace App\Repository;

use App\Entity\PersonDocument;
use App\Entity\TelegramUser;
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
}
