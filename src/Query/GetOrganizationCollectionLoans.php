<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\ClubLoan;
use SpeedPuzzling\Web\Results\ClubLoanHolder;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * What attaching a collection to an organization, or detaching it, does to the open loans and listings around it
 * (docs/features/collections/organization-collections.md O8, O9) - read by the page that asks first and by the
 * handlers that do it, so both say the same.
 */
readonly final class GetOrganizationCollectionLoans
{
    /**
     * Of a loan `lp`: its latest hand-over - or the loan itself, one from before those were kept (ClubLoanHolder::$state).
     */
    private const string SQL_STATE = 'COALESCE((SELECT latest.id FROM lent_puzzle_transfer latest WHERE latest.lent_puzzle_id = lp.id ORDER BY latest.transferred_at DESC, latest.id DESC LIMIT 1), lp.id)';

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The holder's open loans that become the club's when the collection is attached: the puzzle is in the collection,
     * the holder has it among no other own puzzles (then we can not tell which box went out), and the club lends none
     * of it yet (one open loan per owner and puzzle).
     *
     * @return list<string>
     */
    public function movingOnAttach(string $collectionId, string $holderId, string $organizationId): array
    {
        $ownElsewhere = OwnedCollectionItem::condition('own');

        /** @var list<string> $ids */
        $ids = $this->database->executeQuery(<<<SQL
SELECT lp.id
FROM lent_puzzle lp
WHERE lp.owner_player_id = :holderId
    AND EXISTS (
        SELECT 1 FROM collection_item ci
        WHERE ci.collection_id = :collectionId AND ci.player_id = :holderId AND ci.puzzle_id = lp.puzzle_id
    )
    AND NOT EXISTS (
        SELECT 1 FROM collection_item own
        WHERE own.player_id = :holderId AND own.puzzle_id = lp.puzzle_id
            AND own.collection_id IS DISTINCT FROM CAST(:collectionId AS uuid)
            AND {$ownElsewhere}
    )
    AND NOT EXISTS (
        SELECT 1 FROM lent_puzzle club WHERE club.organization_id = :organizationId AND club.puzzle_id = lp.puzzle_id
    )
ORDER BY lp.id
SQL, ['collectionId' => $collectionId, 'holderId' => $holderId, 'organizationId' => $organizationId])->fetchFirstColumn();

        return $ids;
    }

    /**
     * The puzzles of this collection the organization has lent out now - what taking the collection out locks before it reads
     * which loans leave with it (ClubLoanLock).
     *
     * @return list<string>
     */
    public function puzzlesLentFrom(string $collectionId, string $organizationId): array
    {
        /** @var list<string> $puzzleIds */
        $puzzleIds = $this->database->executeQuery(<<<SQL
SELECT lp.puzzle_id
FROM lent_puzzle lp
WHERE lp.organization_id = :organizationId
    AND EXISTS (SELECT 1 FROM collection_item ci WHERE ci.collection_id = :collectionId AND ci.puzzle_id = lp.puzzle_id)
SQL, ['collectionId' => $collectionId, 'organizationId' => $organizationId])->fetchFirstColumn();

        return $puzzleIds;
    }

    /**
     * The club's open loans that go back to the holder when the collection is detached: the puzzle is in this
     * collection and in no other collection of the organization. Not those the holder has at home themselves
     * (endingOnDetach()).
     *
     * @return list<string>
     */
    public function movingOnDetach(string $collectionId, string $organizationId, string $holderId): array
    {
        return $this->leavingWith($collectionId, $organizationId, $holderId, 'lp.current_holder_player_id IS DISTINCT FROM CAST(:holderId AS uuid)');
    }

    /**
     * Of the club's loans leaving with the collection those its holder borrowed (O20): nobody lends to themselves, so
     * detaching ends them.
     *
     * @return list<string>
     */
    public function endingOnDetach(string $collectionId, string $organizationId, string $holderId): array
    {
        return $this->leavingWith($collectionId, $organizationId, $holderId, 'lp.current_holder_player_id = CAST(:holderId AS uuid)');
    }

    /**
     * @return list<string>
     */
    private function leavingWith(string $collectionId, string $organizationId, string $holderId, string $whoHasIt): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->executeQuery(<<<SQL
SELECT lp.id
FROM lent_puzzle lp
WHERE lp.organization_id = :organizationId
    AND EXISTS (SELECT 1 FROM collection_item ci WHERE ci.collection_id = :collectionId AND ci.puzzle_id = lp.puzzle_id)
    AND NOT EXISTS (
        SELECT 1 FROM collection_item other
        JOIN collection other_collection ON other_collection.id = other.collection_id
        WHERE other_collection.organization_id = :organizationId
            AND other_collection.id <> :collectionId
            AND other.puzzle_id = lp.puzzle_id
    )
    AND {$whoHasIt}
ORDER BY lp.id
SQL, ['collectionId' => $collectionId, 'organizationId' => $organizationId, 'holderId' => $holderId])->fetchFirstColumn();

        return $ids;
    }

    /**
     * Of the loans that would go back to the holder: how many of their puzzles the holder lends out personally right
     * now as well - two open loans of one owner and puzzle can not be, so detaching waits for a return.
     */
    public function blockingDetach(string $collectionId, string $organizationId, string $holderId): int
    {
        $moving = $this->movingOnDetach($collectionId, $organizationId, $holderId);

        if ($moving === []) {
            return 0;
        }

        $count = $this->database->executeQuery(<<<SQL
SELECT COUNT(*)
FROM lent_puzzle club
WHERE club.id IN (:ids)
    AND EXISTS (SELECT 1 FROM lent_puzzle personal WHERE personal.owner_player_id = :holderId AND personal.puzzle_id = club.puzzle_id)
SQL, ['ids' => $moving, 'holderId' => $holderId], ['ids' => ArrayParameterType::STRING])->fetchOne();

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * How many of the collection's puzzles the holder offers on their sell/swap list - they stay the holder's listings.
     */
    public function listingsAmong(string $collectionId, string $holderId): int
    {
        $count = $this->database->executeQuery(<<<SQL
SELECT COUNT(DISTINCT ssli.puzzle_id)
FROM sell_swap_list_item ssli
WHERE ssli.player_id = :holderId
    AND EXISTS (SELECT 1 FROM collection_item ci WHERE ci.collection_id = :collectionId AND ci.puzzle_id = ssli.puzzle_id)
SQL, ['collectionId' => $collectionId, 'holderId' => $holderId])->fetchOne();

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Which of these puzzles are on the organization's shelf - in one of its collections. A club lends only those (O7).
     *
     * @param list<string> $puzzleIds
     * @return list<string>
     */
    public function onShelf(string $organizationId, array $puzzleIds): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        /** @var list<string> $shelved */
        $shelved = $this->database->executeQuery(
            <<<SQL
SELECT DISTINCT ci.puzzle_id
FROM collection_item ci
JOIN collection c ON c.id = ci.collection_id
WHERE c.organization_id = :organizationId AND ci.puzzle_id IN (:puzzleIds)
SQL,
            ['organizationId' => $organizationId, 'puzzleIds' => $puzzleIds],
            ['puzzleIds' => ArrayParameterType::STRING],
        )->fetchFirstColumn();

        return $shelved;
    }

    /**
     * The puzzles the organization has lent out now - for anybody who may ask it: a lent puzzle is shown as lent out,
     * not askable (O14). Never who has it.
     *
     * @return list<string>
     */
    public function lentOut(string $organizationId): array
    {
        /** @var list<string> $lent */
        $lent = $this->database->executeQuery(
            'SELECT puzzle_id FROM lent_puzzle WHERE organization_id = :organizationId',
            ['organizationId' => $organizationId],
        )->fetchFirstColumn();

        return $lent;
    }

    /**
     * Who has a puzzle of this collection the organization has lent out - null: it is at home, or not in the collection.
     * For whoever may lend it, like open().
     */
    public function whoHas(string $organizationId, string $collectionId, string $puzzleId): null|ClubLoanHolder
    {
        $state = self::SQL_STATE;

        /** @var array{state: string, player_id: null|string, name: null|string, code: null|string}|false $row */
        $row = $this->database->executeQuery(<<<SQL
SELECT {$state} AS state, holder.id AS player_id, COALESCE(holder.name, lp.current_holder_name) AS name, holder.code
FROM lent_puzzle lp
LEFT JOIN player holder ON holder.id = lp.current_holder_player_id
WHERE lp.organization_id = :organizationId
    AND lp.puzzle_id = :puzzleId
    AND EXISTS (SELECT 1 FROM collection_item ci WHERE ci.collection_id = :collectionId AND ci.puzzle_id = lp.puzzle_id)
SQL, ['organizationId' => $organizationId, 'collectionId' => $collectionId, 'puzzleId' => $puzzleId])->fetchAssociative();

        if ($row === false) {
            return null;
        }

        return new ClubLoanHolder(
            playerId: $row['player_id'],
            name: $row['code'] !== null ? PlayerDisplayName::of($row['name'], $row['code']) : ($row['name'] ?? ''),
            value: $row['code'] !== null ? '#' . $row['code'] : ($row['name'] ?? ''),
            state: $row['state'],
        );
    }

    /**
     * The state (ClubLoanHolder::$state) of those of these puzzles the organization has lent out - for the handler that
     * compares it with what the sender saw.
     *
     * @param list<string> $puzzleIds
     * @return array<string, string> puzzle id => state
     */
    public function states(string $organizationId, array $puzzleIds): array
    {
        /** @var array<string, string> $states */
        $states = $this->database->executeQuery(
            'SELECT lp.puzzle_id, ' . self::SQL_STATE . ' AS state FROM lent_puzzle lp WHERE lp.organization_id = :organizationId AND lp.puzzle_id IN (:puzzleIds)',
            ['organizationId' => $organizationId, 'puzzleIds' => $puzzleIds],
            ['puzzleIds' => ArrayParameterType::STRING],
        )->fetchAllKeyValue();

        return $states;
    }

    /**
     * The club's open loans by puzzle, for the cards of its collections ("Lent to … · 3 Dec", the note, Returned, Pass on)
     * - for the organization's team only (O7, O24).
     *
     * @return array<string, ClubLoan> puzzle id => loan
     */
    public function open(string $organizationId): array
    {
        /** @var list<array{id: string, puzzle_id: string, since: string, notes: null|string, holder_name: null|string, holder_code: null|string}> $rows */
        $rows = $this->database->executeQuery(
            <<<SQL
SELECT lp.id, lp.puzzle_id, lp.notes,
    COALESCE((SELECT MAX(lpt.transferred_at) FROM lent_puzzle_transfer lpt WHERE lpt.lent_puzzle_id = lp.id), lp.lent_at) AS since,
    COALESCE(holder.name, lp.current_holder_name) AS holder_name, holder.code AS holder_code
FROM lent_puzzle lp
LEFT JOIN player holder ON holder.id = lp.current_holder_player_id
WHERE lp.organization_id = :organizationId
SQL,
            ['organizationId' => $organizationId],
        )->fetchAllAssociative();

        $loans = [];

        foreach ($rows as $row) {
            $loans[$row['puzzle_id']] = new ClubLoan(
                loanId: $row['id'],
                puzzleId: $row['puzzle_id'],
                borrowerName: $row['holder_code'] !== null
                    ? PlayerDisplayName::of($row['holder_name'], $row['holder_code'])
                    : ($row['holder_name'] ?? ''),
                since: new DateTimeImmutable($row['since']),
                note: $row['notes'],
            );
        }

        return $loans;
    }

    /**
     * Statuses with nothing in them: on an organization's collection page the holder's own lists never show (O13), and the
     * club's loans are open().
     */
    public static function noStatuses(): UserPuzzleStatuses
    {
        return new UserPuzzleStatuses([], [], [], [], [], [], []);
    }
}
