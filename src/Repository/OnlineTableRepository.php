<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineTable;
use SpeedPuzzling\Web\Entity\OnlineTableSeat;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Value\LiveVideoScope;

readonly final class OnlineTableRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws LoungeRefused `table_gone` - not of this lounge
     */
    public function getOfScope(string $scope, string $tableId): OnlineTable
    {
        $table = Uuid::isValid($tableId) ? $this->entityManager->find(OnlineTable::class, strtolower($tableId)) : null;

        if (!$table instanceof OnlineTable || $table->scope !== strtolower($scope)) {
            throw new LoungeRefused('table_gone');
        }

        return $table;
    }

    public function find(string $tableId): null|OnlineTable
    {
        if (!Uuid::isValid($tableId)) {
            return null;
        }

        return $this->entityManager->find(OnlineTable::class, strtolower($tableId));
    }

    /**
     * Is a chat line's scope this lounge day or one of its tables (F3: a table's chat is `table:{id}`)?
     */
    public function isOfDay(null|string $lineScope, string $dayScope): bool
    {
        if ($lineScope === null) {
            return false;
        }

        $lineScope = strtolower($lineScope);

        if ($lineScope === strtolower($dayScope)) {
            return true;
        }

        $tableId = LiveVideoScope::fromValue($lineScope)->tableId();

        return $tableId !== null && $this->find($tableId)?->scope === strtolower($dayScope);
    }

    /**
     * The lounge's tables not closed by a write yet, with their seats - **one statement**, as the database has them now (the
     * rows this request holds are read over: the answer is everybody's, SharedAnswers). Whether one is still open is
     * LoungeTables' rule.
     *
     * @return list<OnlineTable>
     */
    public function notClosedOf(string $scope): array
    {
        /** @var list<OnlineTable> $tables */
        $tables = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(OnlineTable::class, 't')
            ->where('t.scope = :scope')
            ->andWhere('t.closedAt IS NULL')
            ->orderBy('t.number')
            ->setParameter('scope', strtolower($scope))
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $tables;
    }

    /**
     * The highest number given in the lounge (closed tables too): the next one is "Table n + 1"
     */
    public function highestNumberOf(string $scope): int
    {
        $number = $this->entityManager->createQueryBuilder()
            ->select('MAX(t.number)')
            ->from(OnlineTable::class, 't')
            ->where('t.scope = :scope')
            ->setParameter('scope', strtolower($scope))
            ->getQuery()
            ->getSingleScalarResult();

        return is_numeric($number) ? (int) $number : 0;
    }

    /**
     * The prune (PruneOnlineMessagesHandler): a lounge closes hours after its last round - a bulk statement on purpose, its
     * seats go with it (FK cascade)
     */
    public function deleteOpenedBefore(DateTimeImmutable $before): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->delete(OnlineTable::class, 't')
            ->where('t.openedAt < :before')
            ->setParameter('before', $before)
            ->getQuery()
            ->execute();
    }

    public function save(OnlineTable $table): void
    {
        $this->entityManager->persist($table);
    }

    /**
     * @param list<string> $tableIds
     * @return list<OnlineTableSeat>
     */
    public function seatsOf(array $tableIds): array
    {
        if ($tableIds === []) {
            return [];
        }

        /** @var list<OnlineTableSeat> $seats */
        $seats = $this->entityManager->createQueryBuilder()
            ->select('s', 'p', 'h')
            ->from(OnlineTableSeat::class, 's')
            ->leftJoin('s.participant', 'p')
            ->leftJoin('s.host', 'h')
            ->where('s.table IN (:tables)')
            ->orderBy('s.since')
            ->addOrderBy('s.id')
            ->setParameter('tables', array_map(strtolower(...), $tableIds))
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $seats;
    }

    /**
     * Every seat of these participants in the event's lounges (taken out, solving again)
     *
     * @param list<string> $participantIds
     * @return list<OnlineTableSeat>
     */
    public function seatsOfParticipants(string $competitionId, array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<OnlineTableSeat> $seats */
        $seats = $this->entityManager->createQueryBuilder()
            ->select('s', 't')
            ->from(OnlineTableSeat::class, 's')
            ->join('s.table', 't')
            ->where('t.competition = :competitionId')
            ->andWhere('s.participant IN (:participantIds)')
            ->setParameter('competitionId', strtolower($competitionId))
            ->setParameter('participantIds', array_map(strtolower(...), $participantIds))
            ->getQuery()
            ->getResult();

        return $seats;
    }

    public function saveSeat(OnlineTableSeat $seat): void
    {
        $this->entityManager->persist($seat);
    }

    public function deleteSeat(OnlineTableSeat $seat): void
    {
        $this->entityManager->remove($seat);
    }
}
