<?php

namespace App\Repository;

use App\Entity\Account;
use App\Entity\PropertyExtract;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Extracts per object, newest first. The newest one is the current extract; the rest are
 * the panel's history.
 *
 * @extends ServiceEntityRepository<PropertyExtract>
 */
class PropertyExtractRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PropertyExtract::class);
    }

    public function currentFor(Account $account): ?PropertyExtract
    {
        return $this->historyFor($account)[0] ?? null;
    }

    /** @return PropertyExtract[] newest first */
    public function historyFor(Account $account): array
    {
        return $this->createQueryBuilder('e')
            ->andWhere('e.account = :a')->setParameter('a', $account)
            ->orderBy('e.uploaded_at', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * The current extract of each of these objects, keyed by account id.
     *
     * @param Account[] $accounts
     * @return array<int, PropertyExtract>
     */
    public function currentForAccounts(array $accounts): array
    {
        $ids = array_values(array_filter(array_map(static fn (Account $a): ?int => $a->getId(), $accounts)));

        if ($ids === []) {
            return [];
        }

        $current = [];

        foreach ($this->createQueryBuilder('e')
            ->andWhere('IDENTITY(e.account) IN (:ids)')->setParameter('ids', $ids)
            ->orderBy('e.uploaded_at', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()
            ->getResult() as $extract) {
            // Ascending, so the newest of each object is the one left standing.
            $current[(int)$extract->getAccount()?->getId()] = $extract;
        }

        return $current;
    }

    /**
     * Date of the current extract of every object that has one, keyed by account id — one
     * query for the whole register of 966 cards, not one per card.
     *
     * @return array<int, \DateTimeInterface>
     */
    public function uploadDatesByAccount(): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('IDENTITY(e.account) AS account_id', 'MAX(e.uploaded_at) AS uploaded_at')
            ->groupBy('e.account')
            ->getQuery()
            ->getArrayResult();

        $dates = [];

        foreach ($rows as $row) {
            $dates[(int)$row['account_id']] = $row['uploaded_at'] instanceof \DateTimeInterface
                ? $row['uploaded_at']
                : new \DateTimeImmutable((string)$row['uploaded_at']);
        }

        return $dates;
    }
}
