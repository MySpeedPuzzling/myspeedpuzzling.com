<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Results\CollectionListEntry;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Results\SolvedPuzzleOverview;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Value\ResultPhotoPaths;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;
use SpeedPuzzling\Web\Value\EventResultsImport\EventTeamName;
use Symfony\Contracts\Service\ResetInterface;

final class GetPlayerSolvedPuzzles implements ResetInterface
{
    /**
     * Players already found to exist in this request: pages read the solo, duo and team
     * lists of the same player one after another, each of which checks the player.
     *
     * @var array<string, true>
     */
    private array $existingPlayerIds = [];

    public function __construct(
        readonly private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        readonly private GetTeamPlayers $getTeamPlayers,
        readonly private ClockInterface $clock,
        readonly private SecretPuzzlesOnLists $secretPuzzlesOnLists,
        readonly private HiddenPlayers $hiddenPlayers,
        readonly private ResultPhotosVisibility $resultPhotosVisibility,
    ) {
    }

    /**
     * A relay team's result (docs/features/event-results-import/solo-and-relays.md §2) on the profile: the team's total,
     * how many puzzles the relay had, and the round that ranks it - its link (the result detail of the puzzle leaves
     * relay results out). Expects `LEFT JOIN relay_result ON relay_result.id = <alias>.relay_result_id`; NULL / 0 for
     * every other result, which reads no extra row.
     */
    private function relayColumns(string $alias): string
    {
        return <<<SQL
relay_result.seconds AS relay_total_seconds,
    CASE WHEN {$alias}.relay_result_id IS NOT NULL THEN (SELECT COUNT(*) FROM puzzle_solving_time leg WHERE leg.relay_result_id = {$alias}.relay_result_id) ELSE 0 END AS relay_puzzle_count,
    CASE WHEN {$alias}.relay_result_id IS NOT NULL THEN (SELECT round.slug FROM competition_round round WHERE round.id = {$alias}.competition_round_id) END AS relay_round_slug
SQL;
    }

    public function reset(): void
    {
        $this->existingPlayerIds = [];
    }

    /**
     * @throws PlayerNotFound
     */
    public function getOldestResultDate(string $playerId): null|DateTimeImmutable
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $query = <<<SQL
SELECT MIN(finished_at) AS first_date
FROM puzzle_solving_time
WHERE
    player_id = :playerId
    OR (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
LIMIT 1
SQL;

        /** @var false|null|string $result */
        $result = $this->database->executeQuery($query, [
            'playerId' => $playerId,
        ])->fetchOne();

        if ($result === false || $result === null) {
            return null;
        }

        return new DateTimeImmutable($result);
    }

    /**
     * The statistics page's period picker: how many solves each month has ('Y-m' => count), newest first - exactly the
     * rows getNewestResultDate() reads (a finished_at, never suspicious, never unfinished, the hidden-player filters).
     * A result known only to its year is on no month (docs/features/data-import/date-precision.md).
     *
     * @return array<string, int>
     * @throws PlayerNotFound
     */
    public function countSolvesPerMonth(string $playerId): array
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $countsAsSolve = CountsAsSolve::condition('pst');
        $notHiddenSolo = $this->hiddenPlayers->sqlExclude('pst.player_id');
        $notHiddenTeam = $this->hiddenPlayers->sqlExcludeTeam('pst.team');

        $query = <<<SQL
SELECT to_char(own.finished_at, 'YYYY-MM') AS month, COUNT(*) AS solves
FROM (
    SELECT pst.finished_at
    FROM puzzle_solving_time pst
    WHERE pst.player_id = :playerId
        AND pst.puzzling_type = 'solo'
        AND pst.finished_at IS NOT NULL
        AND pst.finished_at_precision IS DISTINCT FROM 'year'
        AND pst.suspicious = false
        AND {$countsAsSolve}
        {$notHiddenSolo}
    UNION ALL
    SELECT pst.finished_at
    FROM puzzle_solving_time pst
    WHERE pst.team IS NOT NULL
        AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
        AND pst.puzzling_type IN ('duo', 'team')
        AND pst.finished_at IS NOT NULL
        AND pst.finished_at_precision IS DISTINCT FROM 'year'
        AND pst.suspicious = false
        AND {$countsAsSolve}
        {$notHiddenTeam}
) own
GROUP BY month
ORDER BY month DESC
SQL;

        /** @var array<string, int|string> $rows */
        $rows = $this->database->executeQuery($query, [
            'playerId' => $playerId,
        ])->fetchAllKeyValue();

        return array_map(static fn (int|string $count): int => (int) $count, $rows);
    }

    /**
     * The newest result's date that the statistics page counts - the page opens on its month when the current one has
     * nothing yet (PlayerStatisticsController). Exactly the rows soloByPlayerId() / groupByPlayerId() give the page
     * with a period (a finished_at, the hidden-player filters) and PerCategoryStatistics then counts: never a
     * suspicious result, never an unfinished one (CountsAsSolve). Otherwise the chosen month could show nothing again.
     * Each branch reads only the player's own rows (the player_id index, the team GIN index).
     */
    public function getNewestResultDate(string $playerId): null|DateTimeImmutable
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $countsAsSolve = CountsAsSolve::condition('pst');
        $notHiddenSolo = $this->hiddenPlayers->sqlExclude('pst.player_id');
        $notHiddenTeam = $this->hiddenPlayers->sqlExcludeTeam('pst.team');

        $query = <<<SQL
SELECT GREATEST(
    (
        SELECT MAX(own.finished_at)
        FROM (
            SELECT pst.finished_at
            FROM puzzle_solving_time pst
            WHERE pst.player_id = :playerId
                AND pst.puzzling_type = 'solo'
                AND pst.finished_at IS NOT NULL
                AND pst.suspicious = false
                AND {$countsAsSolve}
                {$notHiddenSolo}
            -- A fence: the player's own rows through the player_id index. Without it the planner walked every solo
            -- result newest first (custom_pst_finished_at_solo) until it met this player's - 121k rows for a busy
            -- player whose last solve was months ago
            OFFSET 0
        ) own
    ),
    (
        SELECT pst.finished_at
        FROM puzzle_solving_time pst
        WHERE pst.team IS NOT NULL
            AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
            AND pst.puzzling_type IN ('duo', 'team')
            AND pst.finished_at IS NOT NULL
            AND pst.suspicious = false
            AND {$countsAsSolve}
            {$notHiddenTeam}
        ORDER BY pst.finished_at DESC
        LIMIT 1
    )
) AS last_date
SQL;

        /** @var false|null|string $result */
        $result = $this->database->executeQuery($query, [
            'playerId' => $playerId,
        ])->fetchOne();

        if ($result === false || $result === null) {
            return null;
        }

        return new DateTimeImmutable($result);
    }

    /**
     * @throws PuzzleSolvingTimeNotFound
     */
    public function byTimeId(string $timeId): SolvedPuzzleDetail
    {
        if (Uuid::isValid($timeId) === false) {
            throw new PuzzleSolvingTimeNotFound();
        }

        // Solo: hidden with its player. Group: by its members alone, so that the viewer's own group
        // time stays even when a hidden player tracked it
        $notHidden = $this->hiddenPlayers->sqlExclude('(CASE WHEN puzzle_solving_time.team IS NULL THEN puzzle_solving_time.player_id END)')
            . $this->hiddenPlayers->sqlExcludeTeam('puzzle_solving_time.team');
        $publicCompetition = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $extraPhotos = ResultPhotoPaths::sqlColumn('puzzle_solving_time');

        $query = <<<SQL
SELECT
    puzzle_solving_time.id as time_id,
    puzzle.id AS puzzle_id,
    puzzle_solving_time.puzzling_team_id::varchar AS team_id,
    puzzle.name AS puzzle_name,
    puzzle.alternative_names AS puzzle_alternative_names,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    (puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp) AS puzzle_image_hidden,
    puzzle_solving_time.seconds_to_solve AS time,
    puzzle_solving_time.pieces_placed,
    puzzle_solving_time.seconds_spent,
    puzzle_solving_time.finished_later_seconds,
    puzzle_solving_time.time_limit_seconds,
    puzzle_solving_time.kept_going_seconds,
    puzzle_solving_time.time_limit_typed,
    puzzle_solving_time.player_id AS player_id,
    pieces_count,
    player.name AS player_name,
    puzzle_solving_time.comment,
    manufacturer.name AS manufacturer_name,
    manufacturer.id AS manufacturer_id,
    finished_at,
    puzzle_solving_time.finished_at_precision,
    puzzle_solving_time.tracked_at,
    finished_puzzle_photo,
    {$extraPhotos},
    -- "Show to others" for the edit form's switch (docs/features/result-photos.md) - no row: never decided
    (SELECT rm.photos_public FROM result_media rm WHERE rm.puzzle_solving_time_id = puzzle_solving_time.id) AS photos_public,
    first_attempt,
    puzzle_solving_time.unboxed,
    competition.id AS competition_id,
    puzzle_solving_time.competition_series_id AS series_pick_id,
    (competition.series_id IS NOT NULL) AS competition_is_edition,
    (puzzle_solving_time.created_via = 'event_import') AS imported_from_event,
    puzzle_solving_time.created_via,
    -- Its round, while its event is public: the recap of an unfinished result links the round's results
    CASE WHEN {$publicCompetition} THEN round.name END AS round_name,
    CASE WHEN {$publicCompetition} THEN round.generated_name END AS round_generated_name,
    CASE WHEN {$publicCompetition} THEN round.slug END AS round_slug,
    CASE WHEN {$publicCompetition} THEN c.name END AS round_competition_name,
    CASE WHEN {$publicCompetition} THEN c.slug END AS round_competition_slug,
    CASE WHEN {$publicCompetition} THEN cs.slug END AS round_series_slug,
    puzzle_solving_time.competition_round_id AS round_id,
    CASE
        WHEN puzzle_solving_time.team IS NOT NULL THEN
            JSON_AGG(
                JSON_BUILD_OBJECT(
                    'player_id', player_elem.player ->> 'player_id',
                    'player_name', COALESCE(p.name, player_elem.player ->> 'player_name'),
                    'player_code', p.code,
                    'player_country', p.country,
                    'is_private', {$this->privateProfileAccess->sqlIsPrivate('p')},
                    'player_avatar', CASE WHEN {$this->privateProfileAccess->sqlIsPrivate('p')} THEN NULL ELSE p.avatar END,
                    'anonymous_slot', player_elem.player ->> 'anonymous_slot',
                    -- The recap's pair/team prediction shows nothing to others of a line-up with a member out of the rankings
                    'ranking_opted_out', COALESCE(p.ranking_opted_out, false)
                ) ORDER BY player_elem.ordinality
            )
        ELSE NULL
    END AS players
FROM puzzle_solving_time
    LEFT JOIN LATERAL json_array_elements(puzzle_solving_time.team -> 'puzzlers') WITH ORDINALITY AS player_elem(player, ordinality) ON puzzle_solving_time.team IS NOT NULL
    LEFT JOIN player p ON p.id = (player_elem.player ->> 'player_id')::UUID
    INNER JOIN puzzle ON puzzle.id = puzzle_solving_time.puzzle_id
    INNER JOIN player ON puzzle_solving_time.player_id = player.id
    INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
    LEFT JOIN competition ON competition.id = puzzle_solving_time.competition_id
    LEFT JOIN competition_round round ON round.id = puzzle_solving_time.competition_round_id
    LEFT JOIN competition c ON c.id = round.competition_id
    LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE puzzle_solving_time.id = :timeId
    {$notHidden}
GROUP BY puzzle_solving_time.id, puzzle.id, player.id, manufacturer.id, competition.id, round.id, c.id, cs.id
SQL;

        /**
         * @var false|array{
         *     time_id: string,
         *     team_id: null|string,
         *     player_id: string,
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     puzzle_alternative_names: string,
         *     manufacturer_name: string,
         *     manufacturer_id: string,
         *     puzzle_image: null|string,
         *     puzzle_image_ratio: null|string,
         *     puzzle_image_hidden: bool,
         *     time: int,
         *     pieces_count: int,
         *     comment: null|string,
         *     players: null|string,
         *     finished_at: null|string,
     *     finished_at_precision: null|string,
         *     tracked_at: string,
         *     finished_puzzle_photo: string,
         *     first_attempt: bool,
         *     unboxed: bool,
         *     competition_id: null|string,
         *     series_pick_id: null|string,
         *     competition_is_edition: bool,
         *     created_via: null|string,
         *     round_id: null|string,
         * } $row
         */
        $row = $this->database
            ->executeQuery($query, [
                'timeId' => $timeId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAssociative();

        if (is_array($row) === false) {
            throw new PuzzleSolvingTimeNotFound();
        }

        return SolvedPuzzleDetail::fromDatabaseRow($row);
    }

    /**
     * @return array<SolvedPuzzle>
     * @throws PlayerNotFound
     */
    public function soloByPlayerId(
        string $playerId,
        null|DateTimeImmutable $dateFrom = null,
        null|DateTimeImmutable $dateTo = null,
        bool $onlyFirstTries = false,
    ): array {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $this->assertPlayerExists($playerId);

        $notHidden = $this->hiddenPlayers->sqlExclude('player.id');
        // The photos (docs/features/result-photos.md §4): to whoever may edit the result, to others when it shows them
        $photos = ResultPhotoPaths::sqlVisibleColumns('puzzle_solving_time');
        $photoAccess = ResultPhotoPaths::sqlAccessJoin($this->resultPhotosVisibility->sqlVisibleToViewer('puzzle_solving_time', 'puzzle'));
        // "Solved N×" - an unfinished result is listed, but is not a solve (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('puzzle_solving_time');

        $query = <<<SQL
WITH solved_counts AS (
    SELECT
        puzzle_id,
        COUNT(id) AS solved_times
    FROM puzzle_solving_time
    WHERE puzzling_type = 'solo'
      AND player_id = :playerId
      AND {$countsAsSolve}
    GROUP BY puzzle_id
)
SELECT
    puzzle_solving_time.id as time_id,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.alternative_names AS puzzle_alternative_names,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    puzzle_solving_time.seconds_to_solve AS time,
    puzzle_solving_time.pieces_placed,
    puzzle_solving_time.seconds_spent,
    puzzle_solving_time.finished_later_seconds,
    puzzle_solving_time.time_limit_seconds,
    puzzle_solving_time.kept_going_seconds,
    puzzle_solving_time.player_id AS player_id,
    -- A single person's result imported from an event and claimed (solo-and-relays.md §1): released, never edited
    (puzzle_solving_time.created_via = 'event_import') AS imported_from_event,
    pieces_count,
    player.name AS player_name,
    player.code AS player_code,
    player.country AS player_country,
    puzzle.identification_number AS puzzle_identification_number,
    puzzle_solving_time.comment,
    puzzle_solving_time.tracked_at,
    finished_at,
    puzzle_solving_time.finished_at_precision,
    manufacturer.name AS manufacturer_name,
    {$photos},
    first_attempt,
    puzzle_solving_time.unboxed,
    COALESCE(solved_counts.solved_times, 0) AS solved_times,
    competition.id AS competition_id,
    competition.shortcut AS competition_shortcut,
    competition.name AS competition_name,
    competition.slug AS competition_slug,
    cs.name AS competition_series_name,
    cs.shortcut AS competition_series_shortcut,
    cs.slug AS competition_series_slug,
    puzzle_solving_time.suspicious,
    -- The prediction made for this time, only where one was made (the profile's prediction sorts)
    CASE WHEN puzzle_solving_time.predictable = true THEN puzzle_solving_time.predicted_seconds END AS predicted_seconds,
    {$this->relayColumns('puzzle_solving_time')}
FROM puzzle_solving_time
    INNER JOIN puzzle ON puzzle.id = puzzle_solving_time.puzzle_id
    INNER JOIN player ON puzzle_solving_time.player_id = player.id
    INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
    LEFT JOIN solved_counts ON solved_counts.puzzle_id = puzzle_solving_time.puzzle_id
    LEFT JOIN competition ON competition.id = puzzle_solving_time.competition_id
    LEFT JOIN competition_series cs ON cs.id = COALESCE(competition.series_id, puzzle_solving_time.competition_series_id)
    LEFT JOIN relay_result ON relay_result.id = puzzle_solving_time.relay_result_id
    {$photoAccess}
WHERE
    puzzle_solving_time.player_id = :playerId
    AND puzzle_solving_time.puzzling_type = 'solo'
    {$notHidden}
SQL;

        if ($onlyFirstTries === true) {
            $query .= <<<SQL
    AND puzzle_solving_time.first_attempt = true
SQL;
        }

        if ($dateFrom !== null || $dateTo !== null) {
            $query .= <<<SQL
    AND puzzle_solving_time.finished_at IS NOT NULL
SQL;
        }

        if ($dateFrom !== null) {
            $query .= <<<SQL
    AND puzzle_solving_time.finished_at >= :dateFrom
SQL;
        }

        if ($dateTo !== null) {
            $query .= <<<SQL
    AND puzzle_solving_time.finished_at <= :dateTo
SQL;
        }

        $query .= <<<SQL
    ORDER BY puzzle_solving_time.seconds_to_solve, puzzle_solving_time.id
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                'dateFrom' => $dateFrom?->format('Y-m-d H:i:s'),
                'dateTo' => $dateTo?->format('Y-m-d H:i:s'),
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): SolvedPuzzle {
            /**
             * @var array{
             *     time_id: string,
             *     player_id: string,
             *     player_name: null|string,
             *     player_code: string,
             *     player_country: null|string,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_alternative_names: string,
             *     manufacturer_name: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     time: int,
             *     pieces_count: int,
             *     comment: null|string,
             *     tracked_at: string,
             *     finished_puzzle_photo: null|string,
             *     puzzle_identification_number: null|string,
             *     finished_at: null|string,
             *     finished_at_precision: null|string,
             *     first_attempt: bool,
             *     unboxed: bool,
             *     solved_times: int,
             *     competition_id: null|string,
             *     competition_name: null|string,
             *     competition_shortcut: null|string,
             *     competition_slug: null|string,
             *     competition_series_name: null|string,
             *     competition_series_shortcut: null|string,
             *     competition_series_slug: null|string,
             *     suspicious: bool,
             *     predicted_seconds: null|int,
             * } $row
             */

            return SolvedPuzzle::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * @return array<SolvedPuzzle>
     * @throws PlayerNotFound
     */
    public function soloByPlayerIdAndPuzzleId(string $playerId, string $puzzleId): array
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('player.id');
        // "Solved N×" - an unfinished result is listed, but is not a solve (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('puzzle_solving_time');

        $query = <<<SQL
WITH solved_counts AS (
    SELECT
        puzzle_id,
        COUNT(id) AS solved_times
    FROM puzzle_solving_time
    WHERE puzzling_type = 'solo'
      AND player_id = :playerId
      AND {$countsAsSolve}
      AND puzzle_id = :puzzleId
    GROUP BY puzzle_id
)
SELECT
    puzzle_solving_time.id as time_id,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.alternative_names AS puzzle_alternative_names,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    puzzle_solving_time.seconds_to_solve AS time,
    puzzle_solving_time.pieces_placed,
    puzzle_solving_time.seconds_spent,
    puzzle_solving_time.finished_later_seconds,
    puzzle_solving_time.time_limit_seconds,
    puzzle_solving_time.kept_going_seconds,
    puzzle_solving_time.player_id AS player_id,
    -- A single person's result imported from an event and claimed (solo-and-relays.md §1): released, never edited
    (puzzle_solving_time.created_via = 'event_import') AS imported_from_event,
    pieces_count,
    player.name AS player_name,
    player.code AS player_code,
    player.country AS player_country,
    puzzle.identification_number AS puzzle_identification_number,
    puzzle_solving_time.comment,
    puzzle_solving_time.tracked_at,
    finished_at,
    puzzle_solving_time.finished_at_precision,
    manufacturer.name AS manufacturer_name,
    puzzle_solving_time.finished_puzzle_photo AS finished_puzzle_photo,
    first_attempt,
    puzzle_solving_time.unboxed,
    COALESCE(solved_counts.solved_times, 0) AS solved_times,
    competition.id AS competition_id,
    competition.shortcut AS competition_shortcut,
    competition.name AS competition_name,
    competition.slug AS competition_slug,
    cs.name AS competition_series_name,
    cs.shortcut AS competition_series_shortcut,
    cs.slug AS competition_series_slug,
    puzzle_solving_time.suspicious
FROM puzzle_solving_time
    INNER JOIN puzzle ON puzzle.id = puzzle_solving_time.puzzle_id
    INNER JOIN player ON puzzle_solving_time.player_id = player.id
    INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
    LEFT JOIN solved_counts ON solved_counts.puzzle_id = puzzle_solving_time.puzzle_id
    LEFT JOIN competition ON competition.id = puzzle_solving_time.competition_id
    LEFT JOIN competition_series cs ON cs.id = COALESCE(competition.series_id, puzzle_solving_time.competition_series_id)
WHERE
    puzzle_solving_time.player_id = :playerId
    AND puzzle_solving_time.puzzle_id = :puzzleId
    AND puzzle_solving_time.puzzling_type = 'solo'
    {$notHidden}
ORDER BY COALESCE(finished_at, puzzle_solving_time.tracked_at) ASC, puzzle_solving_time.tracked_at ASC, puzzle_solving_time.id ASC
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                'puzzleId' => $puzzleId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): SolvedPuzzle {
            /**
             * @var array{
             *     time_id: string,
             *     player_id: string,
             *     player_name: null|string,
             *     player_code: string,
             *     player_country: null|string,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_alternative_names: string,
             *     manufacturer_name: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     time: null|int,
             *     pieces_count: int,
             *     comment: null|string,
             *     tracked_at: string,
             *     finished_puzzle_photo: null|string,
             *     puzzle_identification_number: null|string,
             *     finished_at: null|string,
             *     finished_at_precision: null|string,
             *     first_attempt: bool,
             *     unboxed: bool,
             *     solved_times: int,
             *     competition_id: null|string,
             *     competition_name: null|string,
             *     competition_shortcut: null|string,
             *     competition_slug: null|string,
             *     competition_series_name: null|string,
             *     competition_series_shortcut: null|string,
             *     competition_series_slug: null|string,
             *     suspicious: bool,
             * } $row
             */

            return SolvedPuzzle::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * @return array<SolvedPuzzle>
     * @throws PlayerNotFound
     */
    public function duoByPlayerId(
        string $playerId,
        null|DateTimeImmutable $dateFrom = null,
        null|DateTimeImmutable $dateTo = null,
        bool $onlyFirstTries = false,
    ): array {
        return $this->groupsByPlayerId($playerId, ['duo'], $dateFrom, $dateTo, $onlyFirstTries)['duo'];
    }

    /**
     * @return array<SolvedPuzzle>
     * @throws PlayerNotFound
     */
    public function teamByPlayerId(
        string $playerId,
        null|DateTimeImmutable $dateFrom = null,
        null|DateTimeImmutable $dateTo = null,
        bool $onlyFirstTries = false,
    ): array {
        return $this->groupsByPlayerId($playerId, ['team'], $dateFrom, $dateTo, $onlyFirstTries)['team'];
    }

    /**
     * The player's pairs and teams together - duoByPlayerId() and teamByPlayerId() in one statement and one members
     * lookup, for the pages that show both (profile results, activity calendar, statistics, API v0)
     *
     * @return array{duo: array<SolvedPuzzle>, team: array<SolvedPuzzle>}
     * @throws PlayerNotFound
     */
    public function groupByPlayerId(
        string $playerId,
        null|DateTimeImmutable $dateFrom = null,
        null|DateTimeImmutable $dateTo = null,
        bool $onlyFirstTries = false,
    ): array {
        $groups = $this->groupsByPlayerId($playerId, ['duo', 'team'], $dateFrom, $dateTo, $onlyFirstTries);

        return ['duo' => $groups['duo'], 'team' => $groups['team']];
    }

    /**
     * Pair and/or team times the player took part in, fastest first (equal times by id), each with its members
     *
     * @param non-empty-list<'duo'|'team'> $types
     * @return array<string, array<SolvedPuzzle>> puzzling type => its times, a key for every requested type
     * @throws PlayerNotFound
     */
    private function groupsByPlayerId(
        string $playerId,
        array $types,
        null|DateTimeImmutable $dateFrom,
        null|DateTimeImmutable $dateTo,
        bool $onlyFirstTries,
    ): array {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $this->assertPlayerExists($playerId);

        $notHidden = $this->hiddenPlayers->sqlExcludeTeam('puzzle_solving_time.team');
        $eventTeamName = EventTeamName::sql('pst');
        // The photos (docs/features/result-photos.md §4): to whoever may edit the result, to others when it shows them
        // and nobody of it is masked for the viewer - and not those the player hid from their profile
        $photos = ResultPhotoPaths::sqlVisibleColumns('pst');
        $photoAccess = ResultPhotoPaths::sqlAccessJoin($this->resultPhotosVisibility->sqlVisibleOnProfile('pst', 'puzzle', ':playerId'));

        $query = <<<SQL
WITH filtered_pst_ids AS (
    SELECT id
    FROM puzzle_solving_time
    WHERE
        (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
        AND puzzling_type IN (:types)
        {$notHidden}
SQL;

        if ($dateFrom !== null || $dateTo !== null) {
            $query .= <<<SQL
    AND puzzle_solving_time.finished_at IS NOT NULL
SQL;
        }

        if ($dateFrom !== null) {
            $query .= <<<SQL
    AND puzzle_solving_time.finished_at >= :dateFrom
SQL;
        }

        if ($dateTo !== null) {
            $query .= <<<SQL
    AND puzzle_solving_time.finished_at <= :dateTo
SQL;
        }

        if ($onlyFirstTries === true) {
            $query .= <<<SQL
    AND puzzle_solving_time.first_attempt = true
SQL;
        }

        $query .= <<<SQL
)
SELECT
    pst.id as time_id,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.alternative_names AS puzzle_alternative_names,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    pst.seconds_to_solve AS time,
    pst.pieces_placed,
    pst.seconds_spent,
    pst.finished_later_seconds,
    pst.time_limit_seconds,
    pst.kept_going_seconds,
    pst.player_id AS player_id,
    pieces_count,
    {$photos},
    tracked_at,
    finished_at,
    pst.finished_at_precision,
    puzzle.identification_number AS puzzle_identification_number,
    pst.comment,
    manufacturer.name AS manufacturer_name,
    pst.puzzling_team_id::varchar AS team_id,
    {$eventTeamName} AS team_name,
    first_attempt,
    pst.unboxed,
    competition.id AS competition_id,
    competition.shortcut AS competition_shortcut,
    competition.name AS competition_name,
    competition.slug AS competition_slug,
    cs.name AS competition_series_name,
    cs.shortcut AS competition_series_shortcut,
    cs.slug AS competition_series_slug,
    pst.suspicious,
    (pst.created_via = 'event_import') AS imported_from_event,
    -- The people of an imported event result nobody has claimed yet: "+N" next to the claimers
    CASE WHEN pst.created_via = 'event_import' THEN (
        SELECT COUNT(*)
        FROM json_array_elements(pst.team -> 'puzzlers') AS slot(puzzler)
        WHERE slot.puzzler ->> 'anonymous_slot' IS NOT NULL
    ) ELSE 0 END AS anonymous_count,
    {$this->relayColumns('pst')},
    pst.puzzling_type
FROM filtered_pst_ids fids
INNER JOIN puzzle_solving_time pst ON pst.id = fids.id
INNER JOIN puzzle ON puzzle.id = pst.puzzle_id
INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
LEFT JOIN competition ON competition.id = pst.competition_id
LEFT JOIN competition_series cs ON cs.id = COALESCE(competition.series_id, pst.competition_series_id)
LEFT JOIN relay_result ON relay_result.id = pst.relay_result_id
{$photoAccess}
ORDER BY pst.seconds_to_solve ASC, pst.id
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                'types' => $types,
                'dateFrom' => $dateFrom?->format('Y-m-d H:i:s'),
                'dateTo' => $dateTo?->format('Y-m-d H:i:s'),
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ], [
                'types' => ArrayParameterType::STRING,
            ])
            ->fetchAllAssociative();

        /** @var array<string> $timeIds */
        $timeIds = array_column($data, 'time_id');

        $players = $this->getTeamPlayers->byIds($timeIds);

        $groups = array_fill_keys($types, []);

        foreach ($data as $row) {
            /**
             * @var array{
             *     time_id: string,
             *     team_id: null|string,
             *     player_id: string,
             *     player_name: null,
             *     player_code: string,
             *     player_country: null,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_alternative_names: string,
             *     manufacturer_name: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     time: int,
             *     pieces_count: int,
             *     comment: null|string,
             *     finished_puzzle_photo: null|string,
             *     puzzle_identification_number: null|string,
             *     tracked_at: string,
             *     finished_at: null|string,
             *     finished_at_precision: null|string,
             *     first_attempt: bool,
             *     unboxed: bool,
             *     competition_id: null|string,
             *     competition_name: null|string,
             *     competition_shortcut: null|string,
             *     competition_slug: null|string,
             *     competition_series_name: null|string,
             *     competition_series_shortcut: null|string,
             *     competition_series_slug: null|string,
             *     suspicious: bool,
             *     puzzling_type: string,
             * } $row
             */

            $row['players'] = $players[$row['time_id']] ?? null;

            // Dummy placeholder values
            $row['player_name'] = null;
            $row['player_code'] = '';
            $row['player_country'] = null;

            $groups[$row['puzzling_type']][] = SolvedPuzzle::fromDatabaseRow($row);
        }

        return $groups;
    }

    /**
     * Count distinct puzzles solved by player (solo or in team) - an unfinished result is not a solve (CountsAsSolve)
     *
     * @throws PlayerNotFound
     */
    public function countByPlayerId(string $playerId): int
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $countsAsSolve = CountsAsSolve::condition('puzzle_solving_time');
        $shown = $this->secretPuzzlesOnLists->sqlOnListOf($playerId, 'puzzle_solving_time.puzzle_id');

        $query = <<<SQL
SELECT COUNT(DISTINCT puzzle_id)
FROM puzzle_solving_time
WHERE
    (
        player_id = :playerId
        OR (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
    )
    AND {$countsAsSolve}{$shown}
SQL;

        /** @var int|false $result */
        $result = $this->database->executeQuery($query, [
            'playerId' => $playerId,
        ])->fetchOne();

        return $result !== false ? (int) $result : 0;
    }

    /**
     * Get a single solved puzzle by puzzle ID and player ID
     *
     * @throws PlayerNotFound
     */
    public function byPuzzleIdAndPlayerId(string $puzzleId, string $playerId): null|SolvedPuzzleOverview
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $notHidden = $this->hiddenPlayers->sqlExcludeTeam('puzzle_solving_time.team');

        // The "Solved puzzles" card - an unfinished result is not a solve (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('puzzle_solving_time');
        $codes = PuzzleSecrecy::sqlCodes('puzzle', 'search_codes');

        $query = <<<SQL
SELECT
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.alternative_names AS puzzle_alternative_names,
    puzzle.search_names,
    {$codes},
    puzzle.pieces_count,
    manufacturer.name AS manufacturer_name,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS image_ratio,
    puzzle_solving_time.finished_at,
    puzzle_solving_time.finished_at_precision
FROM puzzle_solving_time
    INNER JOIN puzzle ON puzzle.id = puzzle_solving_time.puzzle_id
    INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE puzzle.id = :puzzleId
  AND (
    puzzle_solving_time.player_id = :playerId
    OR (puzzle_solving_time.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
  )
  AND {$countsAsSolve}
  {$notHidden}
ORDER BY COALESCE(puzzle_solving_time.finished_at, puzzle_solving_time.tracked_at) DESC, puzzle_solving_time.id DESC
LIMIT 1
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'puzzleId' => $puzzleId,
                'playerId' => $playerId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAssociative();

        if ($data === false) {
            return null;
        }

        /**
         * @var array{
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     puzzle_alternative_names: string,
         *     search_names: null|string,
         *     search_codes: null|string,
         *     pieces_count: int,
         *     manufacturer_name: null|string,
         *     image: null|string,
         *     image_ratio: null|string,
         *     finished_at: null|string,
     *     finished_at_precision: null|string,
         * } $data
         */

        return new SolvedPuzzleOverview(
            puzzleId: $data['puzzle_id'],
            puzzleName: $data['puzzle_name'],
            puzzleAlternativeNames: PuzzleNames::fromJson($data['puzzle_alternative_names']),
            searchNames: $data['search_names'],
            searchCodes: $data['search_codes'],
            piecesCount: $data['pieces_count'],
            manufacturerName: $data['manufacturer_name'],
            image: $data['image'],
            imageRatio: $data['image_ratio'] !== null ? (float) $data['image_ratio'] : null,
            finishedAt: $data['finished_at'] !== null ? new DateTimeImmutable($data['finished_at']) : null,
            datePrecision: DatePrecision::ofStored($data['finished_at_precision']),
        );
    }

    /**
     * Get all solved puzzles for list display, ordered alphabetically by puzzle name
     *
     * @param null|list<string> $puzzleIds Only these of them, null = the whole list
     * @return array<SolvedPuzzleOverview>
     * @throws PlayerNotFound
     */
    public function allByPlayerId(string $playerId, null|array $puzzleIds = null): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        $codes = PuzzleSecrecy::sqlCodes('puzzle', 'search_codes');

        $data = $this->solvedList($playerId, <<<SQL
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.alternative_names AS puzzle_alternative_names,
    puzzle.search_names,
    {$codes},
    puzzle.pieces_count,
    manufacturer.name AS manufacturer_name,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS image_ratio,
    puzzle_solving_time.finished_at,
    puzzle_solving_time.finished_at_precision
SQL, ['now' => $this->clock->now()->format('Y-m-d H:i:s')], $puzzleIds);

        return array_map(static function (array $row): SolvedPuzzleOverview {
            /**
             * @var array{
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_alternative_names: string,
             *     search_names: null|string,
             *     search_codes: null|string,
             *     pieces_count: int,
             *     manufacturer_name: null|string,
             *     image: null|string,
             *     image_ratio: null|string,
             *     finished_at: null|string,
             *     finished_at_precision: null|string,
             * } $row
             */

            return new SolvedPuzzleOverview(
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
                searchNames: $row['search_names'],
                searchCodes: $row['search_codes'],
                piecesCount: $row['pieces_count'],
                manufacturerName: $row['manufacturer_name'],
                image: $row['image'],
                imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                finishedAt: $row['finished_at'] !== null ? new DateTimeImmutable($row['finished_at']) : null,
                datePrecision: DatePrecision::ofStored($row['finished_at_precision']),
            );
        }, $data);
    }

    /**
     * The puzzles of allByPlayerId(), in the same order
     *
     * @return list<string>
     * @throws PlayerNotFound
     */
    public function puzzleIdsOf(string $playerId): array
    {
        return array_map(
            static fn (array $row): string => is_string($row['puzzle_id']) ? $row['puzzle_id'] : '',
            $this->solvedList($playerId, 'puzzle.id AS puzzle_id'),
        );
    }

    /**
     * What the search and the filters read of every puzzle of allByPlayerId(), in the same order (Services\CollectionListData)
     *
     * @return list<CollectionListEntry>
     * @throws PlayerNotFound
     */
    public function entriesOf(string $playerId): array
    {
        $codes = PuzzleSecrecy::sqlCodes('puzzle', 'search_codes');

        /** @var list<array{puzzle_id: string, puzzle_name: string, search_names: null|string, search_codes: null|string, pieces_count: int, manufacturer_name: null|string}> $rows */
        $rows = $this->solvedList($playerId, <<<SQL
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.search_names,
    {$codes},
    puzzle.pieces_count,
    manufacturer.name AS manufacturer_name
SQL, ['now' => $this->clock->now()->format('Y-m-d H:i:s')]);

        return array_map(static fn (array $row): CollectionListEntry => new CollectionListEntry(
            puzzleId: $row['puzzle_id'],
            name: $row['puzzle_name'],
            searchNames: $row['search_names'] ?? '',
            searchCodes: $row['search_codes'] ?? '',
            piecesCount: $row['pieces_count'],
            brandName: $row['manufacturer_name'],
            // The page says no barcode of a solved puzzle
            ean: null,
        ), $rows);
    }

    /**
     * The one statement of the "Solved puzzles" list: which puzzles, in which order, and of each the latest solve
     *
     * @param array<string, string> $params What the columns need
     * @param null|non-empty-list<string> $puzzleIds
     * @return list<array<string, mixed>>
     * @throws PlayerNotFound
     */
    private function solvedList(string $playerId, string $columns, array $params = [], null|array $puzzleIds = null): array
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $solvedBy = $this->sqlSolvedListCondition();
        $shown = $this->secretPuzzlesOnLists->sqlOnListOf($playerId, 'puzzle_solving_time.puzzle_id');
        $only = $puzzleIds === null ? '' : ' AND puzzle_solving_time.puzzle_id IN (:puzzleIds)';

        return $this->database
            ->executeQuery(
                <<<SQL
SELECT DISTINCT ON (puzzle.name, puzzle.id)
{$columns}
FROM puzzle_solving_time
    INNER JOIN puzzle ON puzzle.id = puzzle_solving_time.puzzle_id
    INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE {$solvedBy}{$shown}{$only}
ORDER BY puzzle.name ASC, puzzle.id, COALESCE(puzzle_solving_time.finished_at, puzzle_solving_time.tracked_at) DESC, puzzle_solving_time.id DESC
SQL,
                [
                    ...$params,
                    'playerId' => $playerId,
                    ...($puzzleIds === null ? [] : ['puzzleIds' => $puzzleIds]),
                ],
                $puzzleIds === null ? [] : ['puzzleIds' => ArrayParameterType::STRING],
            )
            ->fetchAllAssociative();
    }

    /**
     * Which of `$puzzleIds` the owner has solved, exactly as the owner's "Solved puzzles" list shows them to the
     * current viewer (allByPlayerId(): the same condition) - for the owner's solves on a collection page somebody else
     * opens (docs/features/collections/home-collection/README.md "Owner tools", "Solved by the owner"). The caller
     * has already decided that the viewer may see both the collection and that list.
     *
     * One statement, which also answers the block the viewer cannot see in their own profile row: the owner blocked
     * the viewer (the viewer's own blocks never get this far - GetPlayerProfile::byId() refuses the owner). Then null
     * = nothing about the owner's solves, not even that there are none. `$viewerId` null = a guest.
     *
     * @param list<string> $puzzleIds
     * @return null|array<string, true> puzzle id => true
     */
    public function solvedAmongForViewer(string $ownerId, null|string $viewerId, array $puzzleIds): null|array
    {
        if (Uuid::isValid($ownerId) === false || ($viewerId !== null && Uuid::isValid($viewerId) === false)) {
            return null;
        }

        $puzzleIds = array_values(array_filter($puzzleIds, static fn (string $id): bool => Uuid::isValid($id)));
        $solvedBy = $this->sqlSolvedListCondition();
        $ownerBlockedViewer = $viewerId === null
            ? 'false'
            : 'EXISTS (SELECT 1 FROM user_block WHERE user_block.blocker_id = :playerId AND user_block.blocked_id = :viewerId)';

        $query = <<<SQL
SELECT
    {$ownerBlockedViewer} AS blocked,
    (
        SELECT json_agg(DISTINCT puzzle_solving_time.puzzle_id)
        FROM puzzle_solving_time
        WHERE puzzle_solving_time.puzzle_id IN (:puzzleIds)
            AND {$solvedBy}
    ) AS solved
SQL;

        /** @var false|array{blocked: bool, solved: null|string} $row */
        $row = $this->database
            ->executeQuery(
                $query,
                [
                    'playerId' => $ownerId,
                    // An empty list still binds one value that is no puzzle
                    'puzzleIds' => $puzzleIds === [] ? [Uuid::NIL] : $puzzleIds,
                    ...($viewerId === null ? [] : ['viewerId' => $viewerId]),
                ],
                ['puzzleIds' => ArrayParameterType::STRING],
            )
            ->fetchAssociative();

        if ($row === false || $row['blocked'] === true) {
            return null;
        }

        $solved = [];
        $decoded = $row['solved'] !== null ? json_decode($row['solved'], true) : [];

        foreach (is_array($decoded) ? $decoded : [] as $puzzleId) {
            if (is_string($puzzleId)) {
                $solved[$puzzleId] = true;
            }
        }

        return $solved;
    }

    /**
     * The rows of the "Solved puzzles" list (`puzzle_solving_time` unaliased, the owner as `:playerId`): the player's
     * own and their pairs' / teams' results, a pair / team with somebody the viewer blocked left out (HiddenPlayers),
     * an unfinished result is not a solve (CountsAsSolve). A result waiting for verification still is one - the list
     * shows the puzzle, never a time, as the player's own chips do (GetUserPuzzleStatuses).
     */
    private function sqlSolvedListCondition(): string
    {
        $notHidden = $this->hiddenPlayers->sqlExcludeTeam('puzzle_solving_time.team');
        $countsAsSolve = CountsAsSolve::condition('puzzle_solving_time');

        return <<<SQL
(
        puzzle_solving_time.player_id = :playerId{$notHidden}
        OR (puzzle_solving_time.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID))){$notHidden}
    )
    AND {$countsAsSolve}
SQL;
    }

    /**
     * @throws PlayerNotFound
     */
    private function assertPlayerExists(string $playerId): void
    {
        if (isset($this->existingPlayerIds[$playerId])) {
            return;
        }

        $exists = $this->database->executeQuery(
            'SELECT 1 FROM player WHERE id = :playerId',
            ['playerId' => $playerId],
        )->fetchOne();

        if ($exists === false) {
            throw new PlayerNotFound();
        }

        $this->existingPlayerIds[$playerId] = true;
    }
}
