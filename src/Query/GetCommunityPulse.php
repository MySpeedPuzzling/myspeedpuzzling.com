<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\CommunityPulse;
use SpeedPuzzling\Web\Results\CommunityPulsePuzzle;
use SpeedPuzzling\Web\Results\CommunityPulseSolve;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\SuspiciousTimeCaseStatus;
use SpeedPuzzling\Web\Value\SolvingTimeSource;

/**
 * The community's last 24 hours for the apps' home-screen widget (docs/features/mobile-apps/widget.md) and "Today in the
 * community" on the web homepage and the apps' guest Home (CommunityShowcase): how many puzzles were solved, by how many
 * puzzlers, how many pieces, the fastest 500-piece solo solve and the latest solves.
 *
 * Nobody is looking: the answer is one snapshot shared by every app (and every cache between), so it never depends on
 * a viewer - no HiddenPlayers, no PrivateProfileAccess (a signed-in viewer's allow list must never reach a shared
 * snapshot). Instead the named rows apply the strictest rule for everybody:
 * - only solo results with a tracker (`player_id IS NOT NULL`, `team IS NULL`) - no member of a pair or team, no
 *   imported result nobody claimed;
 * - only public players (`player.is_private = false`, the raw column - nobody is revealed to an anonymous widget);
 * - nobody that anybody blocked (`user_block.blocked_id`, self and admin blocks alike): the widget cannot know who
 *   is looking, so a blocked player is left out for everyone - the blocked side cannot tell from a widget that shows
 *   one fastest solve and three latest ones;
 * - the fastest also leaves out players who opted out of rankings (docs/features/opt-out.md) - it is a ranking of the
 *   day.
 *
 * The fastest names a player on every home screen, so it must be a plausible time, not a typo ("3:20" for 3 h 20 min) or
 * a made-up one - nothing is marked suspicious when it is saved, the time verification scan runs twice a day. A
 * candidate is shown only when (fastestIsPlausible()):
 * - it was added at least FASTEST_SETTLED_MINUTES ago - the player's own edit/delete window passes first;
 * - it is not below FASTEST_FLOOR_SECONDS - the fastest 500-piece solo times on record are about 16-17 minutes;
 * - it has no open verification case (`suspicious_time_case` pending or marked);
 * - on a puzzle with at least FASTEST_PUZZLE_MIN_TIMES other solo times, it is not faster than FASTEST_PUZZLE_RATIO of
 *   the fastest of them - beating a well-solved puzzle's record by more than a quarter is not believed.
 * Only the FASTEST_CANDIDATES fastest of the window are checked. When none passes there is no fastest, and the widget
 * shows the most solved puzzle of the day (mostSolved, puzzles only - nobody is named) instead.
 *
 * Every number and row: no suspicious result, no unfinished result as a solve (CountsAsSolve), no import (an
 * organiser's sheet or a player's spreadsheet backfills history) and no result added now that was finished days ago
 * (`finished_at` older than 48 hours) - "the last 24 hours" means puzzles done today, not history typed in today.
 * Series picks need nothing: no event is read.
 */
readonly final class GetCommunityPulse
{
    public const int WINDOW_HOURS = 24;
    // A result added within the window whose finish lies further back is a backfill, not today's puzzling. finished_at
    // may carry only a day (finished_at_precision), so the margin is a second day.
    public const int FINISHED_WITHIN_HOURS = 48;
    public const int FASTEST_PIECES = 500;
    public const int LATEST_LIMIT = 3;
    public const int FASTEST_SETTLED_MINUTES = 30;
    // The fastest 500-piece solo times on record were 16:30 and above (December 2026); a quarter of an hour leaves room
    // for a new record and none for a typo
    public const int FASTEST_FLOOR_SECONDS = 900;
    public const int FASTEST_PUZZLE_MIN_TIMES = 10;
    public const float FASTEST_PUZZLE_RATIO = 0.75;
    public const int FASTEST_CANDIDATES = 10;
    // The most solved puzzle of the day needs at least this many solves - one solve is no "most solved"
    public const int MOST_SOLVED_MIN_SOLVES = 2;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function lastDay(): CommunityPulse
    {
        $now = $this->clock->now();
        $parameters = [
            'now' => $now->format('Y-m-d H:i:s'),
            'since' => $now->modify('-' . self::WINDOW_HOURS . ' hours')->format('Y-m-d H:i:s'),
            'finishedSince' => $now->modify('-' . self::FINISHED_WITHIN_HOURS . ' hours')->format('Y-m-d H:i:s'),
            'eventImport' => SolvingTimeSource::EventImport->value,
            'spreadsheetImport' => SolvingTimeSource::SpreadsheetImport->value,
            'bulk' => SolvingTimeSource::Bulk->value,
            'settledBefore' => $now->modify('-' . self::FASTEST_SETTLED_MINUTES . ' minutes')->format('Y-m-d H:i:s'),
        ];

        $inWindow = self::inWindow('pst');
        $countsAsSolve = CountsAsSolve::condition('recent');
        $piecesPuzzled = CountsAsSolve::piecesPuzzled('recent', 'recent.pieces_count');

        // A person counts once, solo tracker or registered member of a pair or team (guests in a team have no id)
        $numbersQuery = <<<SQL
WITH recent AS MATERIALIZED (
    SELECT pst.player_id, pst.team, pst.pieces_placed, puzzle.pieces_count
    FROM puzzle_solving_time pst
    INNER JOIN puzzle ON puzzle.id = pst.puzzle_id
    WHERE {$inWindow}
)
SELECT
    (SELECT COUNT(*) FROM recent WHERE {$countsAsSolve}) AS solved,
    (SELECT COALESCE(SUM({$piecesPuzzled}), 0) FROM recent) AS pieces,
    (
        SELECT COUNT(DISTINCT person.id)
        FROM (
            SELECT recent.player_id AS id FROM recent WHERE recent.team IS NULL AND recent.player_id IS NOT NULL
            UNION ALL
            SELECT CAST(NULLIF(member.value ->> 'player_id', '') AS uuid)
            FROM recent, json_array_elements(recent.team -> 'puzzlers') AS member
            WHERE recent.team IS NOT NULL
        ) AS person
    ) AS puzzlers
SQL;

        /** @var false|array{solved: int|string, pieces: int|string, puzzlers: int|string} $numbers */
        $numbers = $this->database->executeQuery($numbersQuery, $parameters)->fetchAssociative();

        $named = self::named('pst');
        $columns = self::namedColumns();

        $fastestQuery = self::fastestQuery($inWindow, $named, $columns);
        $fastestRow = $this->database->executeQuery($fastestQuery, $parameters + [
            'openCases' => [SuspiciousTimeCaseStatus::Pending->value, SuspiciousTimeCaseStatus::Marked->value],
        ], ['openCases' => ArrayParameterType::STRING])->fetchAssociative();

        $mostSolvedRow = $this->database->executeQuery(self::mostSolvedQuery($inWindow), $parameters)->fetchAssociative();

        $latestLimit = self::LATEST_LIMIT;
        $isSolve = CountsAsSolve::condition('pst');
        $latestQuery = <<<SQL
SELECT {$columns}
FROM puzzle_solving_time pst
INNER JOIN puzzle ON puzzle.id = pst.puzzle_id
INNER JOIN player ON player.id = pst.player_id
LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE {$inWindow}
    AND {$named}
    AND {$isSolve}
ORDER BY pst.tracked_at DESC, pst.id DESC
LIMIT {$latestLimit}
SQL;

        $latestRows = $this->database->executeQuery($latestQuery, $parameters)->fetchAllAssociative();

        return new CommunityPulse(
            solved: $numbers === false ? 0 : (int) $numbers['solved'],
            puzzlers: $numbers === false ? 0 : (int) $numbers['puzzlers'],
            pieces: $numbers === false ? 0 : (int) $numbers['pieces'],
            fastest: $fastestRow === false ? null : self::solve($fastestRow),
            latest: array_map(self::solve(...), $latestRows),
            mostSolved: $mostSolvedRow === false ? null : self::mostSolved($mostSolvedRow),
            computedAt: DateTimeImmutable::createFromInterface($now),
        );
    }

    /**
     * The results of the window: added within it, finished within FINISHED_WITHIN_HOURS, not suspicious, not imported,
     * not a backlog marked as solved in one go (`bulk` - history, not today's puzzling, even without a date).
     * A result known only to its month or year (`finished_at_precision`, docs/features/data-import/date-precision.md)
     * is history by definition - its first-day `finished_at` is not a day - so it is left out too.
     */
    private static function inWindow(string $alias): string
    {
        return <<<SQL
{$alias}.tracked_at >= CAST(:since AS timestamp)
    AND {$alias}.tracked_at <= CAST(:now AS timestamp)
    AND COALESCE({$alias}.finished_at, {$alias}.tracked_at) >= CAST(:finishedSince AS timestamp)
    AND {$alias}.finished_at_precision IS NULL
    AND {$alias}.suspicious = false
    AND ({$alias}.created_via IS NULL OR {$alias}.created_via NOT IN (:eventImport, :spreadsheetImport, :bulk))
SQL;
    }

    /**
     * A row that names somebody: a solo result of its tracker, a public player nobody blocked, a puzzle that is not
     * secret any more (a secret competition puzzle cannot have times before its reveal - checked anyway)
     */
    private static function named(string $alias): string
    {
        return <<<SQL
{$alias}.player_id IS NOT NULL
    AND {$alias}.team IS NULL
    AND {$alias}.puzzling_type = 'solo'
    AND player.is_private = false
    AND NOT EXISTS (SELECT 1 FROM user_block WHERE user_block.blocked_id = player.id)
    AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= CAST(:now AS timestamp))
SQL;
    }

    /**
     * The fastest plausible 500-piece solo solve of the window (see the class comment). The FASTEST_CANDIDATES fastest
     * named solves are read first, then each is checked - the puzzle's other times are looked up for those few only.
     */
    private static function fastestQuery(string $inWindow, string $named, string $columns): string
    {
        $withinFastestPieces = PiecesRange::sqlWithinClasses('puzzle.pieces_count', [self::FASTEST_PIECES]);
        $floor = self::FASTEST_FLOOR_SECONDS;
        $candidates = self::FASTEST_CANDIDATES;
        $minTimes = self::FASTEST_PUZZLE_MIN_TIMES;
        $ratio = self::FASTEST_PUZZLE_RATIO;

        return <<<SQL
WITH candidate AS MATERIALIZED (
    SELECT pst.id AS time_id, {$columns}
    FROM puzzle_solving_time pst
    INNER JOIN puzzle ON puzzle.id = pst.puzzle_id
    INNER JOIN player ON player.id = pst.player_id
    LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
    WHERE {$inWindow}
        AND {$named}
        AND pst.seconds_to_solve >= {$floor}
        AND pst.tracked_at <= CAST(:settledBefore AS timestamp)
        AND {$withinFastestPieces}
        AND player.ranking_opted_out = false
        AND NOT EXISTS (
            SELECT 1 FROM suspicious_time_case stc WHERE stc.time_id = pst.id AND stc.status IN (:openCases)
        )
    ORDER BY pst.seconds_to_solve, pst.tracked_at, pst.id
    LIMIT {$candidates}
)
SELECT candidate.*
FROM candidate
CROSS JOIN LATERAL (
    SELECT COUNT(*) AS times, MIN(other.seconds_to_solve) AS fastest
    FROM (
        SELECT o.seconds_to_solve
        FROM puzzle_solving_time o
        WHERE o.puzzle_id = candidate.puzzle_id
            AND o.id <> candidate.time_id
            AND o.puzzling_type = 'solo'
            AND o.suspicious = false
            AND o.seconds_to_solve > 0
        ORDER BY o.seconds_to_solve
        LIMIT {$minTimes}
    ) AS other
) AS reference
WHERE reference.times < {$minTimes} OR candidate.seconds_to_solve >= reference.fastest * {$ratio}
ORDER BY candidate.seconds_to_solve, candidate.tracked_at, candidate.time_id
LIMIT 1
SQL;
    }

    /**
     * The puzzle solved most often in the window - the widget's highlight when no fastest solve is plausible. Every
     * kind of result counts (solo, pair, team - an aggregate, nobody is named); a secret puzzle never.
     */
    private static function mostSolvedQuery(string $inWindow): string
    {
        $isSolve = CountsAsSolve::condition('pst');
        $minSolves = self::MOST_SOLVED_MIN_SOLVES;

        return <<<SQL
SELECT puzzle.name AS puzzle_name, puzzle.pieces_count, manufacturer.name AS brand_name, solves.count AS solves
FROM (
    SELECT pst.puzzle_id, COUNT(*) AS count
    FROM puzzle_solving_time pst
    WHERE {$inWindow}
        AND {$isSolve}
    GROUP BY pst.puzzle_id
    HAVING COUNT(*) >= {$minSolves}
) AS solves
INNER JOIN puzzle ON puzzle.id = solves.puzzle_id
LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE puzzle.hide_until IS NULL OR puzzle.hide_until <= CAST(:now AS timestamp)
ORDER BY solves.count DESC, puzzle.name, puzzle.id
LIMIT 1
SQL;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function mostSolved(array $row): CommunityPulsePuzzle
    {
        /** @var array{puzzle_name: string, pieces_count: int|string, brand_name: null|string, solves: int|string} $row */
        return new CommunityPulsePuzzle(
            puzzleName: $row['puzzle_name'],
            brandName: $row['brand_name'],
            pieces: (int) $row['pieces_count'],
            solves: (int) $row['solves'],
        );
    }

    /**
     * The columns of a named row. Its image (only "Today in the community" shows it, the widget's JSON carries none) is
     * NULL while it is held back (`hide_image_until`) - the solve itself stays, with the placeholder cover. A puzzle not
     * approved yet shows its image like its own public page does (Jan, 2026-12-22): a new puzzle many people solve on
     * its first day was a card of question marks. The hides hold whether it is approved or not: `hide_until` drops the row
     * (named()), `hide_image_until` its image.
     */
    private static function namedColumns(): string
    {
        return <<<SQL
pst.seconds_to_solve,
    pst.tracked_at,
    puzzle.id AS puzzle_id,
    CASE
        WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > CAST(:now AS timestamp) THEN NULL
        ELSE puzzle.image
    END AS puzzle_image,
    puzzle.name AS puzzle_name,
    puzzle.pieces_count,
    manufacturer.name AS brand_name,
    player.name AS player_name,
    player.code AS player_code,
    player.country AS player_country
SQL;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function solve(array $row): CommunityPulseSolve
    {
        /**
         * @var array{
         *     seconds_to_solve: null|int|string,
         *     tracked_at: string,
         *     puzzle_id: string,
         *     puzzle_image: null|string,
         *     puzzle_name: string,
         *     pieces_count: int|string,
         *     brand_name: null|string,
         *     player_name: null|string,
         *     player_code: string,
         *     player_country: null|string,
         * } $row
         */
        return new CommunityPulseSolve(
            seconds: $row['seconds_to_solve'] === null ? null : (int) $row['seconds_to_solve'],
            pieces: (int) $row['pieces_count'],
            puzzleName: $row['puzzle_name'],
            brandName: $row['brand_name'],
            playerName: PlayerDisplayName::of($row['player_name'], $row['player_code']),
            playerCountry: $row['player_country'],
            trackedAt: new DateTimeImmutable($row['tracked_at']),
            puzzleId: $row['puzzle_id'],
            puzzleImage: $row['puzzle_image'],
        );
    }
}
