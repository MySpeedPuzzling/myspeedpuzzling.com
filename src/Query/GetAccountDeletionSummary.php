<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\AccountDeletionSummary;

readonly final class GetAccountDeletionSummary
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function byPlayerId(string $playerId): AccountDeletionSummary
    {
        // Every result the player owns, whatever the puzzling type - solo, duo and
        // team times all vanish (or lose this player) with the account; an unfinished
        // result is one of them too, puzzled with its pieces placed and its time spent (CountsAsSolve)
        $piecesPuzzled = CountsAsSolve::piecesPuzzled('puzzle_solving_time', 'puzzle.pieces_count');
        $secondsPuzzled = CountsAsSolve::secondsPuzzled('puzzle_solving_time');

        $timesQuery = <<<SQL
SELECT
    COUNT(puzzle_solving_time.id) AS solving_times_count,
    COALESCE(SUM({$piecesPuzzled}), 0) AS total_pieces,
    COALESCE(SUM({$secondsPuzzled}), 0) AS total_seconds
FROM puzzle_solving_time
INNER JOIN puzzle ON puzzle.id = puzzle_solving_time.puzzle_id
WHERE puzzle_solving_time.player_id = :playerId
SQL;

        /**
         * @var false|array{
         *     solving_times_count: int|string,
         *     total_pieces: int|string,
         *     total_seconds: int|string,
         * } $timesRow
         */
        $timesRow = $this->database
            ->executeQuery($timesQuery, ['playerId' => $playerId])
            ->fetchAssociative();

        // Distinct puzzles across the system collection and every custom one: a
        // puzzle filed in two collections is still one puzzle the user catalogued
        $collectionsQuery = <<<SQL
SELECT
    (SELECT COUNT(DISTINCT collection_item.puzzle_id) FROM collection_item WHERE collection_item.player_id = :playerId) AS collection_puzzles,
    -- Results they hid for now (docs/features/hidden-results.md) - the same statement, no round trip more
    (SELECT COUNT(*) FROM hidden_result WHERE hidden_result.player_id = :playerId) AS hidden_results
SQL;

        /** @var false|array{collection_puzzles: int|string, hidden_results: int|string} $collectionsRow */
        $collectionsRow = $this->database
            ->executeQuery($collectionsQuery, ['playerId' => $playerId])
            ->fetchAssociative();

        return new AccountDeletionSummary(
            solvingTimesCount: is_array($timesRow) ? (int) $timesRow['solving_times_count'] : 0,
            totalPieces: is_array($timesRow) ? (int) $timesRow['total_pieces'] : 0,
            totalSeconds: is_array($timesRow) ? (int) $timesRow['total_seconds'] : 0,
            collectionPuzzlesCount: is_array($collectionsRow) ? (int) $collectionsRow['collection_puzzles'] : 0,
            hiddenResultsCount: is_array($collectionsRow) ? (int) $collectionsRow['hidden_results'] : 0,
        );
    }
}
