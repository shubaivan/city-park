<?php

namespace App\Repository;

use App\Entity\Account;
use App\Entity\PropertyExtract;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PropertyExtract>
 */
class PropertyExtractRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PropertyExtract::class);
    }

    public function forAccount(Account $account): ?PropertyExtract
    {
        return $this->findOneBy(['account' => $account]);
    }

    /**
     * Extracts of these objects, keyed by account id.
     *
     * @param Account[] $accounts
     * @return array<int, PropertyExtract>
     */
    public function forAccounts(array $accounts): array
    {
        $ids = array_values(array_filter(array_map(static fn (Account $a): ?int => $a->getId(), $accounts)));

        if ($ids === []) {
            return [];
        }

        $byAccount = [];

        foreach ($this->createQueryBuilder('e')
            ->andWhere('IDENTITY(e.account) IN (:ids)')->setParameter('ids', $ids)
            ->getQuery()
            ->getResult() as $extract) {
            $byAccount[(int)$extract->getAccount()?->getId()] = $extract;
        }

        return $byAccount;
    }

    /**
     * Upload date of every extract, keyed by account id — one query for the whole register
     * of 966 cards, not one per card.
     *
     * @return array<int, \DateTimeInterface>
     */
    public function uploadDatesByAccount(): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('IDENTITY(e.account) AS account_id', 'e.uploaded_at AS uploaded_at')
            ->getQuery()
            ->getArrayResult();

        $dates = [];

        foreach ($rows as $row) {
            $dates[(int)$row['account_id']] = $row['uploaded_at'];
        }

        return $dates;
    }
}
