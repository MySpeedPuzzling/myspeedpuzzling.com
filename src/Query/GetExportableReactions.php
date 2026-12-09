<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\Export\ExportableReaction;

/**
 * The player's own applause for the library export (docs/features/data-export.md "reactions"):
 * their own data - the result and its puzzle, never the result's owner. One statement. Applause rows only: the removed
 * "Want it" rows wait for the release-2 cleanup (docs/TODO.md "Applause").
 */
readonly final class GetExportableReactions
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<ExportableReaction>
     */
    public function byPlayerId(string $playerId): array
    {
        /** @var list<array{kind: string, created_at: string, result_id: string, puzzle_id: string, puzzle_name: string, brand_name: null|string, pieces_count: int}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT r.kind, r.created_at, r.solving_time_id AS result_id, p.id AS puzzle_id, p.name AS puzzle_name, m.name AS brand_name, p.pieces_count
FROM result_reaction r
    INNER JOIN puzzle_solving_time pst ON pst.id = r.solving_time_id
    INNER JOIN puzzle p ON p.id = pst.puzzle_id
    LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
WHERE r.player_id = :playerId
    AND r.kind = 'applause'
ORDER BY r.created_at, r.id
SQL, ['playerId' => $playerId]);

        return array_map(static fn (array $row): ExportableReaction => new ExportableReaction(
            kind: $row['kind'],
            reactedAt: (new DateTimeImmutable($row['created_at']))->format(DATE_ATOM),
            resultId: $row['result_id'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            brandName: $row['brand_name'],
            piecesCount: $row['pieces_count'],
        ), $rows);
    }
}
