<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\ClubLoan;
use SpeedPuzzling\Web\Results\ClubLoanHolder;
use SpeedPuzzling\Web\Results\ClubLoanOffTheList;
use SpeedPuzzling\Web\Results\OrganizationLending\LentOutPuzzle;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\ClubLoanAsItWas;
use SpeedPuzzling\Web\Value\OfferedPuzzle;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\SearchText;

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
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
        private SecretPuzzleAccess $secretPuzzleAccess,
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
     * The puzzles lent out now from this collection, or in it - what taking the collection out locks before it reads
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
    AND (
        lp.collection_id = :collectionId
        OR EXISTS (SELECT 1 FROM collection_item ci WHERE ci.collection_id = :collectionId AND ci.puzzle_id = lp.puzzle_id)
    )
SQL, ['collectionId' => $collectionId, 'organizationId' => $organizationId])->fetchFirstColumn();

        return $puzzleIds;
    }

    /**
     * The club's open loans that go back to the holder when the collection is detached: those lent from it - also of a
     * puzzle taken off it since - and, where the loan does not say, of a puzzle in this collection and in no other
     * collection of the organization. Not those the holder has at home themselves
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
    AND (lp.collection_id = :collectionId OR (
        lp.collection_id IS NULL
        AND EXISTS (SELECT 1 FROM collection_item ci WHERE ci.collection_id = :collectionId AND ci.puzzle_id = lp.puzzle_id)
        AND NOT EXISTS (
            SELECT 1 FROM collection_item other
            JOIN collection other_collection ON other_collection.id = other.collection_id
            WHERE other_collection.organization_id = :organizationId
                AND other_collection.id <> :collectionId
                AND other.puzzle_id = lp.puzzle_id
        )
    ))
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
     * How many of the collection's puzzles the holder offers on their sell/swap list, alone or in a box - they stay the holder's listings.
     */
    public function listingsAmong(string $collectionId, string $holderId): int
    {
        $pairs = OfferedPuzzle::pairs();
        $count = $this->database->executeQuery(<<<SQL
SELECT COUNT(DISTINCT offered.puzzle_id)
FROM sell_swap_list_item ssli
JOIN {$pairs} offered ON offered.listing_id = ssli.id
WHERE ssli.player_id = :holderId
    AND EXISTS (SELECT 1 FROM collection_item ci WHERE ci.collection_id = :collectionId AND ci.puzzle_id = offered.puzzle_id)
SQL, ['collectionId' => $collectionId, 'holderId' => $holderId])->fetchOne();

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Which of these puzzles are on the organization's shelf - in one of its collections, or in this one of them. A club
     * lends only those (O7).
     *
     * @param list<string> $puzzleIds
     * @return list<string>
     */
    public function onShelf(string $organizationId, array $puzzleIds, null|string $onlyCollectionId = null): array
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
    AND (CAST(:onlyCollectionId AS uuid) IS NULL OR c.id = :onlyCollectionId)
SQL,
            ['organizationId' => $organizationId, 'puzzleIds' => $puzzleIds, 'onlyCollectionId' => $onlyCollectionId],
            ['puzzleIds' => ArrayParameterType::STRING],
        )->fetchFirstColumn();

        return $shelved;
    }

    /**
     * Is this loan of a collection the player is a librarian of? They record its return and hand it on (O23) - never a
     * loan of another collection of the organization.
     */
    public function isLoanOfLibrarian(string $loanId, string $playerId): bool
    {
        $isTheirs = self::sqlIsLoanOfLibrarian('lp', ':playerId');

        return $this->database->executeQuery(
            "SELECT EXISTS (SELECT 1 FROM lent_puzzle lp WHERE lp.id = :loanId AND {$isTheirs})",
            ['loanId' => $loanId, 'playerId' => $playerId],
        )->fetchOne() === true;
    }

    /**
     * The same of a loan that was returned and may come back (Undo): its row is gone, the rule reads what it said.
     */
    public function wasLoanOfLibrarian(ClubLoanAsItWas $loan, string $playerId): bool
    {
        $wasTheirs = self::sqlIsLoanOfLibrarian('lp', ':playerId');

        return $this->database->executeQuery(<<<SQL
SELECT {$wasTheirs}
FROM (SELECT CAST(:organizationId AS uuid) AS organization_id, CAST(:puzzleId AS uuid) AS puzzle_id, CAST(:collectionId AS uuid) AS collection_id, CAST(:lentAt AS timestamp) AS lent_at) lp
SQL, [
            'organizationId' => $loan->organizationId,
            'puzzleId' => $loan->puzzleId,
            'collectionId' => $loan->collectionId,
            'lentAt' => $loan->lentAt->format('Y-m-d H:i:s'),
            'playerId' => $playerId,
        ])->fetchOne() === true;
    }

    /**
     * THE rule whose loan it is (O23): it says from which collection the box went out, and whoever looks after that one has it.
     * One that does not say (lent before that was kept) could only have come from the collections that held the puzzle
     * when it began: it is the librarian's when they look after one of those and there was no other. A puzzle in
     * somebody else's collection too is undecided, so it stays the team's; one added while it is out never brings the
     * loan along.
     */
    private static function sqlIsLoanOfLibrarian(string $loan, string $playerId): string
    {
        $looksAfter = static fn (string $collectionId): string => "EXISTS (SELECT 1 FROM collection_librarian WHERE collection_librarian.collection_id = {$collectionId} AND collection_librarian.player_id = {$playerId})";
        $librarian = $looksAfter('shelf.id');
        $lentFrom = static fn (string $whose): string => <<<SQL
EXISTS (
            SELECT 1 FROM collection_item ci
            JOIN collection shelf ON shelf.id = ci.collection_id
            WHERE shelf.organization_id = {$loan}.organization_id AND ci.puzzle_id = {$loan}.puzzle_id
                AND ci.added_at <= {$loan}.lent_at AND {$whose}
        )
SQL;

        return "CASE WHEN {$loan}.collection_id IS NOT NULL THEN " . $looksAfter($loan . '.collection_id')
            . ' ELSE ' . $lentFrom($librarian) . ' AND NOT ' . $lentFrom('NOT ' . $librarian) . ' END';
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
     * How many of its loans are open, of a librarian theirs - as many as everyOpen() lists.
     */
    public function countOpen(string $organizationId, null|string $librarianId): int
    {
        [$isTheirs] = $this->shownTo($librarianId);
        $count = $this->database->executeQuery("SELECT COUNT(*) FROM lent_puzzle lp WHERE lp.organization_id = :organizationId AND {$isTheirs}", ['organizationId' => $organizationId])->fetchOne();

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Who has a puzzle of this collection the organization has lent out - null: it is at home, or not in the collection.
     * For whoever may lend it, like open(): `$librarianId` = asked by a librarian.
     */
    public function whoHas(string $organizationId, string $collectionId, string $puzzleId, null|string $librarianId): null|ClubLoanHolder
    {
        [$isTheirs, $isMasked] = $this->shownTo($librarianId);
        $state = self::SQL_STATE;

        /** @var array{is_theirs: bool, state: string, player_id: null|string, name: null|string, code: null|string}|false $row */
        $row = $this->database->executeQuery(<<<SQL
SELECT
    {$isTheirs} AS is_theirs,
    {$state} AS state,
    CASE WHEN {$isTheirs} AND NOT {$isMasked} THEN holder.id END AS player_id,
    CASE WHEN {$isTheirs} AND NOT {$isMasked} THEN COALESCE(holder.name, lp.current_holder_name) END AS name,
    CASE WHEN {$isTheirs} AND NOT {$isMasked} THEN holder.code END AS code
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
            name: $row['code'] !== null ? PlayerDisplayName::of($row['name'], $row['code']) : $row['name'],
            value: $row['code'] !== null ? '#' . $row['code'] : $row['name'],
            mayHandOver: $row['is_theirs'],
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
     * What was lent from this collection, is still out and is not in it any more: no card of the list shows it, so the page
     * lists it below. For whoever looks after the collection - `$librarianId` = a librarian, a borrower private to them
     * stays unnamed. The team also gets the organization's loans that name no collection (from before that was kept, or the
     * collection is gone) of a puzzle in none of its collections: they have no card anywhere, so every collection lists them.
     * A puzzle a competition keeps secret by now is unnamed for everybody but its organisers (SecretPuzzleAccess), its return is
     * recorded all the same.
     *
     * @return list<ClubLoanOffTheList>
     */
    public function takenOffWhileOut(string $organizationId, string $collectionId, null|string $librarianId): array
    {
        [$isTheirs, $isMasked] = $this->shownTo($librarianId);
        $orOfNoCollection = $librarianId !== null ? '' : <<<SQL
 OR (
        lp.collection_id IS NULL
        AND NOT EXISTS (
            SELECT 1 FROM collection_item ci
            JOIN collection shelf ON shelf.id = ci.collection_id
            WHERE shelf.organization_id = lp.organization_id AND ci.puzzle_id = lp.puzzle_id
        )
    )
SQL;

        /** @var list<array{id: string, puzzle_id: string, puzzle_name: string, pieces_count: int, manufacturer_name: null|string, image: null|string, since: string, notes: null|string, holder_name: null|string, holder_code: null|string}> $rows */
        $rows = $this->database->executeQuery(<<<SQL
SELECT lp.id, p.id AS puzzle_id, p.name AS puzzle_name, p.pieces_count, m.name AS manufacturer_name,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    COALESCE((SELECT MAX(lpt.transferred_at) FROM lent_puzzle_transfer lpt WHERE lpt.lent_puzzle_id = lp.id), lp.lent_at) AS since,
    CASE WHEN NOT {$isMasked} THEN lp.notes END AS notes,
    CASE WHEN NOT {$isMasked} THEN COALESCE(holder.name, lp.current_holder_name) END AS holder_name,
    CASE WHEN NOT {$isMasked} THEN holder.code END AS holder_code
FROM lent_puzzle lp
JOIN puzzle p ON p.id = lp.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
LEFT JOIN player holder ON holder.id = lp.current_holder_player_id
WHERE lp.organization_id = :organizationId
    AND {$isTheirs}
    AND ((
        lp.collection_id = :collectionId
        AND NOT EXISTS (SELECT 1 FROM collection_item ci WHERE ci.collection_id = lp.collection_id AND ci.puzzle_id = lp.puzzle_id)
    ){$orOfNoCollection})
ORDER BY lp.lent_at DESC, lp.id
SQL, ['organizationId' => $organizationId, 'collectionId' => $collectionId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')])->fetchAllAssociative();

        $secret = $rows === [] ? [] : $this->secretPuzzleAccess->hiddenFromViewerAmong(array_column($rows, 'puzzle_id'));

        return array_map(static fn (array $row): ClubLoanOffTheList => new ClubLoanOffTheList(
            loan: new ClubLoan(
                loanId: $row['id'],
                puzzleId: $row['puzzle_id'],
                mayRecord: true,
                borrowerName: $row['holder_code'] !== null ? PlayerDisplayName::of($row['holder_name'], $row['holder_code']) : $row['holder_name'],
                since: new DateTimeImmutable($row['since']),
                note: $row['notes'],
            ),
            puzzleName: isset($secret[$row['puzzle_id']]) ? null : $row['puzzle_name'],
            piecesCount: isset($secret[$row['puzzle_id']]) ? null : $row['pieces_count'],
            manufacturerName: isset($secret[$row['puzzle_id']]) ? null : $row['manufacturer_name'],
            image: isset($secret[$row['puzzle_id']]) ? null : $row['image'],
        ), $rows);
    }

    /**
     * The club's open loans by puzzle, for the cards of its collections ("Lent to … · 3 Dec", the note, Returned, Pass on)
     * - for whoever looks after them (O7, O24). `$librarianId` = a librarian (O23): of a loan of somebody else's collection
     * they learn that the puzzle is out and nothing more; a borrower private to them, or with a block between the two,
     * stays unnamed - and so does the note, which may well name them.
     *
     * @return array<string, ClubLoan> puzzle id => loan
     */
    public function open(string $organizationId, null|string $librarianId): array
    {
        [$isTheirs, $isMasked] = $this->shownTo($librarianId);

        /** @var list<array{id: string, puzzle_id: string, is_theirs: bool, since: null|string, notes: null|string, holder_name: null|string, holder_code: null|string}> $rows */
        $rows = $this->database->executeQuery(
            <<<SQL
SELECT lp.id, lp.puzzle_id, {$isTheirs} AS is_theirs,
    CASE WHEN {$isTheirs} THEN COALESCE((SELECT MAX(lpt.transferred_at) FROM lent_puzzle_transfer lpt WHERE lpt.lent_puzzle_id = lp.id), lp.lent_at) END AS since,
    CASE WHEN {$isTheirs} AND NOT {$isMasked} THEN lp.notes END AS notes,
    CASE WHEN {$isTheirs} AND NOT {$isMasked} THEN COALESCE(holder.name, lp.current_holder_name) END AS holder_name,
    CASE WHEN {$isTheirs} AND NOT {$isMasked} THEN holder.code END AS holder_code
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
                mayRecord: $row['is_theirs'],
                borrowerName: $row['holder_code'] !== null
                    ? PlayerDisplayName::of($row['holder_name'], $row['holder_code'])
                    : $row['holder_name'],
                since: $row['since'] !== null ? new DateTimeImmutable($row['since']) : null,
                note: $row['notes'],
            );
        }

        return $loans;
    }

    /**
     * Everything the organization has lent out, over all its collections or out of one, the longest out first - the tab "Lent
     * out" of its page "Lending" (O27). For whoever may record the returns, like open(): a librarian (`$librarianId`) gets the
     * loans of their collections alone, and no name and no note of a borrower private to them. A puzzle a competition keeps
     * secret by now has no name, picture or search key.
     *
     * @return list<LentOutPuzzle>
     */
    public function everyOpen(string $organizationId, null|string $librarianId, null|string $collectionId = null, null|string $loanId = null): array
    {
        [$isTheirs, $isMasked] = $this->shownTo($librarianId);
        $looksAfter = $librarianId === null ? '' : 'AND EXISTS (SELECT 1 FROM collection_librarian WHERE collection_librarian.collection_id = shelf.id AND collection_librarian.player_id = ' . EventCollectionSql::viewer($librarianId) . ')';
        $only = ($collectionId !== null ? ' AND lp.collection_id = :collectionId' : '') . ($loanId !== null ? ' AND lp.id = :loanId' : '');
        $now = $this->clock->now();

        /** @var list<array{id: string, puzzle_id: string, puzzle_name: string, pieces_count: int, search_names: null|string, search_codes: null|string, manufacturer_name: null|string, image: null|string, since: string, notes: null|string, holder_name: null|string, holder_code: null|string, pass_on_from: null|string}> $rows */
        $rows = $this->database->executeQuery(<<<SQL
SELECT lp.id, p.id AS puzzle_id, p.name AS puzzle_name, p.pieces_count, p.search_names, p.search_codes, m.name AS manufacturer_name,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    COALESCE((SELECT MAX(lpt.transferred_at) FROM lent_puzzle_transfer lpt WHERE lpt.lent_puzzle_id = lp.id), lp.lent_at) AS since,
    CASE WHEN NOT {$isMasked} THEN lp.notes END AS notes,
    CASE WHEN NOT {$isMasked} THEN COALESCE(holder.name, lp.current_holder_name) END AS holder_name,
    CASE WHEN NOT {$isMasked} THEN holder.code END AS holder_code,
    (
        SELECT shelf.id
        FROM collection shelf
        JOIN collection_item ci ON ci.collection_id = shelf.id AND ci.puzzle_id = lp.puzzle_id
        WHERE shelf.organization_id = lp.organization_id {$looksAfter}
        ORDER BY shelf.id = lp.collection_id DESC NULLS LAST, shelf.id
        LIMIT 1
    ) AS pass_on_from
FROM lent_puzzle lp
JOIN puzzle p ON p.id = lp.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
LEFT JOIN player holder ON holder.id = lp.current_holder_player_id
WHERE lp.organization_id = :organizationId AND {$isTheirs}{$only}
ORDER BY since, lp.id
SQL, [
            'organizationId' => $organizationId,
            'now' => $now->format('Y-m-d H:i:s'),
            ...($collectionId !== null ? ['collectionId' => $collectionId] : []),
            ...($loanId !== null ? ['loanId' => $loanId] : []),
        ])->fetchAllAssociative();

        $secret = $rows === [] ? [] : $this->secretPuzzleAccess->hiddenFromViewerAmong(array_column($rows, 'puzzle_id'));

        return array_map(static function (array $row) use ($secret, $now): LentOutPuzzle {
            $isSecret = isset($secret[$row['puzzle_id']]);
            $since = new DateTimeImmutable($row['since']);
            $days = intdiv($now->getTimestamp() - $since->getTimestamp(), 86400);

            return new LentOutPuzzle(
                loan: new ClubLoan(
                    loanId: $row['id'],
                    puzzleId: $row['puzzle_id'],
                    mayRecord: true,
                    borrowerName: $row['holder_code'] !== null ? PlayerDisplayName::of($row['holder_name'], $row['holder_code']) : $row['holder_name'],
                    since: $since,
                    note: $row['notes'],
                ),
                puzzleName: $isSecret ? null : $row['puzzle_name'],
                piecesCount: $isSecret ? null : $row['pieces_count'],
                manufacturerName: $isSecret ? null : $row['manufacturer_name'],
                image: $isSecret ? null : $row['image'],
                searchLines: $isSecret ? '' : $row['search_names'] . $row['search_codes'] . SearchText::lines([$row['manufacturer_name']]),
                // The window that hands it on names the puzzle
                passOnFromCollectionId: $isSecret ? null : $row['pass_on_from'],
                days: $days > 0 ? $days : null,
            );
        }, $rows);
    }

    /**
     * Of a loan `lp` with its borrower `holder`: is it theirs to act on, and does the borrower stay unnamed? The team
     * (null) acts on every loan and names everybody - whom the club lent to is its own history.
     *
     * @return array{string, string}
     */
    private function shownTo(null|string $librarianId): array
    {
        if ($librarianId === null) {
            return ['true', 'false'];
        }

        $viewer = EventCollectionSql::viewer($librarianId);
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('holder');
        $isBlocked = EventCollectionSql::isBlocked($viewer, 'holder.id');

        return [
            self::sqlIsLoanOfLibrarian('lp', $viewer),
            // Somebody without an account has no row: nothing to hide. Themselves they always see
            "COALESCE(holder.id <> {$viewer} AND ({$isPrivate} OR {$isBlocked}), false)",
        ];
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
