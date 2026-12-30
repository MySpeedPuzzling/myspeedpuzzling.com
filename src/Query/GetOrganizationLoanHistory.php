<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\OrganizationLending\PastLoan;
use SpeedPuzzling\Web\Results\OrganizationLending\PastLoans;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * Who had which puzzle of an organization, from when to when (docs/features/collections/organization-collections.md O28). For
 * whoever may record its loans: the team reads all of it, a librarian (`$librarianId`) what was lent from the collections they look
 * after, a borrower private to them unnamed.
 *
 * A return deletes the loan, so the history is read from the hand-overs (`lent_puzzle_transfer`), one entry per person who had
 * the puzzle. The next hand-over of the same puzzle ends an entry when it is from that very person; else its return was never
 * recorded for the organization, and that is what the entry says - an end is never guessed. Notes go with the return and are not here.
 */
readonly final class GetOrganizationLoanHistory
{
    public const int PER_PAGE = 60;

    /**
     * `had` = one row per person who had a puzzle. The second part: somebody gave back or passed on what was lent before the
     * organization had it; the third: the same while it is still out, where the loan itself knows the start.
     */
    private const string SQL_HAD = <<<SQL
WITH steps AS (
    SELECT lpt.id, lpt.puzzle_id, lpt.lent_puzzle_id, lpt.collection_id, lpt.transfer_type, lpt.transferred_at,
        lpt.from_player_id, lpt.from_player_name, lpt.to_player_id, lpt.to_player_name,
        LEAD(lpt.transferred_at) OVER of_puzzle AS next_at,
        COALESCE(LEAD(lpt.transfer_type) OVER of_puzzle <> 'initial_lend'
            AND LEAD(lpt.from_player_id) OVER of_puzzle IS NOT DISTINCT FROM lpt.to_player_id
            AND LEAD(lpt.from_player_name) OVER of_puzzle IS NOT DISTINCT FROM lpt.to_player_name, false) AS next_ends_it,
        COALESCE(LAG(lpt.transfer_type) OVER of_puzzle <> 'return'
            AND LAG(lpt.to_player_id) OVER of_puzzle IS NOT DISTINCT FROM lpt.from_player_id
            AND LAG(lpt.to_player_name) OVER of_puzzle IS NOT DISTINCT FROM lpt.from_player_name, false) AS start_is_known
    FROM lent_puzzle_transfer lpt
    WHERE lpt.organization_id = :organizationId AND lpt.puzzle_id IS NOT NULL
    WINDOW of_puzzle AS (PARTITION BY lpt.puzzle_id ORDER BY lpt.transferred_at, lpt.id)
), had AS (
    SELECT steps.id, steps.puzzle_id, steps.collection_id, steps.to_player_id AS player_id, steps.to_player_name AS typed_name,
        steps.transferred_at AS since,
        CASE WHEN steps.next_ends_it THEN steps.next_at END AS until,
        steps.next_at IS NULL AND EXISTS (
            SELECT 1 FROM lent_puzzle lp WHERE lp.id = steps.lent_puzzle_id AND lp.organization_id = :organizationId
        ) AS is_out
    FROM steps
    WHERE steps.transfer_type <> 'return'
    UNION ALL
    -- The hand-over that ends it may have an entry of its own (who got the puzzle), so its id is not taken twice
    SELECT steps.id, steps.puzzle_id, steps.collection_id, steps.from_player_id, steps.from_player_name, NULL, steps.transferred_at, false
    FROM steps
    WHERE steps.transfer_type <> 'initial_lend' AND steps.start_is_known = false
    UNION ALL
    SELECT lp.id, lp.puzzle_id, lp.collection_id, lp.current_holder_player_id, lp.current_holder_name,
        COALESCE((SELECT MAX(lpt.transferred_at) FROM lent_puzzle_transfer lpt WHERE lpt.lent_puzzle_id = lp.id), lp.lent_at), NULL, true
    FROM lent_puzzle lp
    WHERE lp.organization_id = :organizationId
        AND NOT EXISTS (SELECT 1 FROM lent_puzzle_transfer lpt WHERE lpt.lent_puzzle_id = lp.id AND lpt.organization_id = lp.organization_id)
)
SQL;

    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The latest first
     *
     * @param null|string $collectionId only what was lent from this one
     */
    public function page(string $organizationId, null|string $librarianId, null|string $collectionId, int $page): PastLoans
    {
        return $this->read(
            $organizationId,
            $librarianId,
            $collectionId !== null ? ' AND had.collection_id = :collectionId' : '',
            $collectionId !== null ? ['collectionId' => $collectionId] : [],
            ' LIMIT ' . self::PER_PAGE . ' OFFSET ' . (max(1, $page) - 1) * self::PER_PAGE,
        );
    }

    /**
     * Everybody who had this puzzle, the latest first
     */
    public function ofPuzzle(string $organizationId, null|string $librarianId, string $puzzleId): PastLoans
    {
        return $this->read($organizationId, $librarianId, ' AND had.puzzle_id = :puzzleId', ['puzzleId' => $puzzleId], '');
    }

    /**
     * How often each puzzle was given to somebody - as many as ofPuzzle() lists, a puzzle never lent is not in it. All puzzles
     * of the organization in one statement: a list asks once, however long it is.
     *
     * @return array<string, int> puzzle id => times
     */
    public function times(string $organizationId, null|string $librarianId): array
    {
        /** @var array<string, int> $times */
        $times = $this->database->executeQuery(
            self::SQL_HAD . ' SELECT had.puzzle_id, COUNT(*) FROM had WHERE ' . self::sqlMayRead($librarianId) . ' GROUP BY had.puzzle_id',
            ['organizationId' => $organizationId],
        )->fetchAllKeyValue();

        return $times;
    }

    /**
     * @param array<string, string> $onlyParameters
     */
    private function read(string $organizationId, null|string $librarianId, string $only, array $onlyParameters, string $limit): PastLoans
    {
        $mayRead = self::sqlMayRead($librarianId);
        $isMasked = 'false';

        if ($librarianId !== null) {
            $viewer = EventCollectionSql::viewer($librarianId);
            $isMasked = "COALESCE(borrower.id <> {$viewer} AND ({$this->privateProfileAccess->sqlIsPrivate('borrower')} OR "
                . EventCollectionSql::isBlocked($viewer, 'borrower.id') . '), false)';
        }

        /** @var list<array{id: string, puzzle_id: string, since: null|string, until: null|string, is_out: bool, total: int, puzzle_name: string, pieces_count: int, manufacturer_name: null|string, image: null|string, is_former: bool, is_typed: bool, has_one_now: bool, borrower_name: null|string, borrower_code: null|string}> $rows */
        $rows = $this->database->executeQuery(
            self::SQL_HAD . <<<SQL

SELECT had.id, had.puzzle_id, had.since, had.until, had.is_out, COUNT(*) OVER () AS total,
    p.name AS puzzle_name, p.pieces_count, m.name AS manufacturer_name,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    borrower.id IS NULL AND COALESCE(TRIM(had.typed_name), '') = '' AS is_former,
    borrower.id IS NULL AND COALESCE(TRIM(had.typed_name), '') <> '' AS is_typed,
    borrower.id IS NULL AND COALESCE(TRIM(had.typed_name) IN (
        SELECT TRIM(lp.current_holder_name) FROM lent_puzzle lp WHERE lp.organization_id = :organizationId AND lp.current_holder_player_id IS NULL AND lp.current_holder_name IS NOT NULL
    ), false) AS has_one_now,
    CASE WHEN NOT {$isMasked} THEN COALESCE(borrower.name, NULLIF(TRIM(had.typed_name), '')) END AS borrower_name,
    CASE WHEN NOT {$isMasked} THEN borrower.code END AS borrower_code
FROM had
JOIN puzzle p ON p.id = had.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
LEFT JOIN player borrower ON borrower.id = had.player_id
WHERE {$mayRead}{$only}
ORDER BY COALESCE(had.since, had.until) DESC, had.since IS NULL, had.id DESC{$limit}
SQL,
            ['organizationId' => $organizationId, 'now' => $this->clock->now()->format('Y-m-d H:i:s'), ...$onlyParameters],
        )->fetchAllAssociative();

        $secret = $rows === [] ? [] : $this->secretPuzzleAccess->hiddenFromViewerAmong(array_values(array_unique(array_column($rows, 'puzzle_id'))));

        return new PastLoans(array_map(static function (array $row) use ($secret): PastLoan {
            $isSecret = isset($secret[$row['puzzle_id']]);

            return new PastLoan(
                id: $row['id'],
                puzzleId: $row['puzzle_id'],
                puzzleName: $isSecret ? null : $row['puzzle_name'],
                piecesCount: $isSecret ? null : $row['pieces_count'],
                manufacturerName: $isSecret ? null : $row['manufacturer_name'],
                image: $isSecret ? null : $row['image'],
                borrowerName: $row['borrower_code'] !== null ? PlayerDisplayName::of($row['borrower_name'], $row['borrower_code']) : $row['borrower_name'],
                isFormer: $row['is_former'],
                isTyped: $row['is_typed'],
                hasOneNow: $row['has_one_now'],
                since: $row['since'] !== null ? new DateTimeImmutable($row['since']) : null,
                until: $row['until'] !== null ? new DateTimeImmutable($row['until']) : null,
                isOut: $row['is_out'],
            );
        }, $rows), $rows[0]['total'] ?? 0);
    }

    /**
     * What was lent before the hand-overs kept their collection names none and is the team's alone. So is that of a collection
     * which left the organization since: it is its holder's own again.
     */
    private static function sqlMayRead(null|string $librarianId): string
    {
        return $librarianId === null ? 'true' : 'had.collection_id IN (
    SELECT looked_after.collection_id
    FROM collection_librarian looked_after
    JOIN collection shelf ON shelf.id = looked_after.collection_id
    WHERE shelf.organization_id = :organizationId AND looked_after.player_id = ' . EventCollectionSql::viewer($librarianId) . '
)';
    }
}
