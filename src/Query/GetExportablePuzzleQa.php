<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\Export\ExportablePuzzleQaEntry;
use SpeedPuzzling\Web\Results\Export\ExportablePuzzleQaHelpful;

/**
 * The player's own puzzle Q&A for the library export (docs/features/data-export.md "puzzle_qa", the privacy policy's
 * "Your questions, answers and tips are part of your data download"): every question, answer and tip they wrote -
 * deleted ones too, with the text while it is kept - and their Helpful marks. Their own words and marks only, never
 * another player's text or id. One statement each.
 */
readonly final class GetExportablePuzzleQa
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<ExportablePuzzleQaEntry>
     */
    public function entriesOf(string $playerId): array
    {
        /** @var list<array{id: string, kind: string, question_id: null|string, puzzle_id: string, puzzle_name: string, pieces_count: int, language: string, content: string, created_at: string, edited_at: null|string, deleted_at: null|string, deleted_by: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT e.id::text AS id, e.kind, e.question_id::text AS question_id, p.id::text AS puzzle_id, p.name AS puzzle_name,
    p.pieces_count, e.language, e.content, e.created_at, e.edited_at, e.deleted_at, e.deleted_by
FROM puzzle_qa_entry e
    INNER JOIN puzzle p ON p.id = e.puzzle_id
WHERE e.player_id = :playerId
ORDER BY e.created_at, e.id
SQL, ['playerId' => $playerId]);

        return array_map(static fn (array $row): ExportablePuzzleQaEntry => new ExportablePuzzleQaEntry(
            entryId: $row['id'],
            kind: $row['kind'],
            questionId: $row['question_id'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            piecesCount: $row['pieces_count'],
            language: $row['language'],
            text: $row['content'] !== '' ? $row['content'] : null,
            writtenAt: (new DateTimeImmutable($row['created_at']))->format(DATE_ATOM),
            editedAt: $row['edited_at'] !== null ? (new DateTimeImmutable($row['edited_at']))->format(DATE_ATOM) : null,
            deletedAt: $row['deleted_at'] !== null ? (new DateTimeImmutable($row['deleted_at']))->format(DATE_ATOM) : null,
            deletedBy: $row['deleted_by'],
        ), $rows);
    }

    /**
     * @return list<ExportablePuzzleQaHelpful>
     */
    public function helpfulOf(string $playerId): array
    {
        /** @var list<array{entry_id: string, kind: string, puzzle_id: string, puzzle_name: string, pieces_count: int, created_at: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT h.entry_id::text AS entry_id, e.kind, p.id::text AS puzzle_id, p.name AS puzzle_name, p.pieces_count, h.created_at
FROM puzzle_qa_helpful h
    INNER JOIN puzzle_qa_entry e ON e.id = h.entry_id
    INNER JOIN puzzle p ON p.id = e.puzzle_id
WHERE h.player_id = :playerId
ORDER BY h.created_at, h.entry_id
SQL, ['playerId' => $playerId]);

        return array_map(static fn (array $row): ExportablePuzzleQaHelpful => new ExportablePuzzleQaHelpful(
            entryId: $row['entry_id'],
            entryKind: $row['kind'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            piecesCount: $row['pieces_count'],
            markedAt: (new DateTimeImmutable($row['created_at']))->format(DATE_ATOM),
        ), $rows);
    }
}
