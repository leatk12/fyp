<?php

namespace App\Repository;

use App\Entity\IndependentAgeAction;
use App\Entity\IndependentAgeRecord;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<IndependentAgeRecord>
 */
class IndependentAgeRecordRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, IndependentAgeRecord::class);
    }

    public function findOneByUuid(string $uuid): ?IndependentAgeRecord
    {
        return $this->findOneBy(['uuid' => $uuid]);
    }

    public function findOneByUuidWithActions(
        string $uuid
    ): ?IndependentAgeRecord {
        return $this->createQueryBuilder('r')
            ->leftJoin('r.actions', 'a')
            ->addSelect('a')
            ->andWhere('r.uuid = :uuid')
            ->setParameter('uuid', $uuid)
            ->orderBy('r.date', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->addOrderBy('a.date', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findPage(int $page, int $limit): array
    {
        return $this->findPageSearchByFullName(
            $page,
            $limit,
            ''
        );
    }

    public function countAllRecords(): int
    {
        return $this->countSearchByFullName('');
    }

    /**
     * @return IndependentAgeRecord[]
     */
    public function findPageSearchByFullName(
        int $page,
        int $limit,
        string $q,
        bool $followUpOnly = false
    ): array {
        $page = max(1, $page);
        $limit = max(1, $limit);

        return $this->searchQuery($q, $followUpOnly)
            ->orderBy('r.date', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function countSearchByFullName(
        string $q,
        bool $followUpOnly = false
    ): int {
        return (int) $this->searchQuery($q, $followUpOnly)
            ->select('COUNT(r.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function searchQuery(
        string $q,
        bool $followUpOnly
    ): QueryBuilder {
        $qb = $this->createQueryBuilder('r');

        $q = trim($q);

        if ($q !== '') {
            $qb->andWhere('LOWER(r.fullName) LIKE :q')
                ->setParameter(
                    'q',
                    '%' . mb_strtolower($q) . '%'
                );
        }

        if ($followUpOnly) {
            $actionClass = IndependentAgeAction::class;

            /*
             * Require at least one action.
             */
            $qb->andWhere(
                "EXISTS (
                    SELECT followUpAction.id
                    FROM $actionClass followUpAction
                    WHERE followUpAction.record = r
                )"
            );

            /*
             * Exclude a client if ANY action has an entered amount.
             *
             * The decimal field stores a blank amount as NULL.
             * Zero and negative values are entered amounts.
             */
            $qb->andWhere(
                "NOT EXISTS (
                    SELECT completedAction.id
                    FROM $actionClass completedAction
                    WHERE completedAction.record = r
                      AND completedAction.outcome IS NOT NULL
                )"
            );
        }

        return $qb;
    }
}