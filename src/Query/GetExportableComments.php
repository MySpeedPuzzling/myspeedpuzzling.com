<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\Export\ExportableComment;

/**
 * The player's own comments on results for the library export (docs/features/data-export.md "comments"): their own
 * words - the result and its puzzle, never the result's owner or another player's text. Deleted ones while their text
 * is kept (30 days). One statement.
 */
readonly final class GetExportableComments
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<ExportableComment>
     */
    public function byPlayerId(string $playerId): array
    {
        /** @var list<array{id: string, created_at: string, edited_at: null|string, deleted_at: null|string, is_reply: bool, content: string, result_id: string, puzzle_id: string, puzzle_name: string, pieces_count: int}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT c.id, c.created_at, c.edited_at, c.deleted_at, (c.parent_id IS NOT NULL) AS is_reply, c.content,
    c.solving_time_id AS result_id, p.id AS puzzle_id, p.name AS puzzle_name, p.pieces_count
FROM result_comment c
    INNER JOIN puzzle_solving_time pst ON pst.id = c.solving_time_id
    INNER JOIN puzzle p ON p.id = pst.puzzle_id
WHERE c.player_id = :playerId
    AND c.content <> ''
ORDER BY c.created_at, c.id
SQL, ['playerId' => $playerId]);

        return array_map(static fn (array $row): ExportableComment => new ExportableComment(
            commentId: $row['id'],
            writtenAt: (new DateTimeImmutable($row['created_at']))->format(DATE_ATOM),
            editedAt: $row['edited_at'] !== null ? (new DateTimeImmutable($row['edited_at']))->format(DATE_ATOM) : null,
            deletedAt: $row['deleted_at'] !== null ? (new DateTimeImmutable($row['deleted_at']))->format(DATE_ATOM) : null,
            isReply: $row['is_reply'],
            text: $row['content'],
            resultId: $row['result_id'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            piecesCount: $row['pieces_count'],
        ), $rows);
    }
}
