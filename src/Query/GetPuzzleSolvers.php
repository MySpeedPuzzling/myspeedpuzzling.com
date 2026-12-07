<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Nette\Utils\Json;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Component\PlayerHeader;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Results\PuzzleSolver;
use SpeedPuzzling\Web\Results\PuzzleSolversGroup;
use SpeedPuzzling\Web\Results\RelaxPuzzleSolve;
use SpeedPuzzling\Web\Results\UnfinishedPuzzleResult;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Value\EventResultsImport\UnclaimedSolo;
use SpeedPuzzling\Web\Value\EventResultsImport\EventTeamName;
use SpeedPuzzling\Web\Value\SkillTier;

/**
 * The puzzle page lists every result. A time without a tracker (an imported event result nobody has claimed,
 * docs/features/event-results-import/README.md): solo rows join their always present player; a pair's/team's row takes
 * it (PuzzleSolversGroup::$addedByPlayerId nullable) with its anonymous slots (PuzzlesSorter keeps two anonymous teams
 * apart); unfinishedByPuzzleId() takes it the same way.
 */
readonly final class GetPuzzleSolvers
{
    /**
     * One row per member of a pair / team time, in the snapshot's order.
     *
     * The members go through unnest() rather than straight out of json_array_elements(): the planner
     * estimates any json_array_elements() call at 100 rows, unnest() at 10. With 100 members per time, the
     * pairs board of London Postcard (541 times) was estimated at 216k, above jit_above_cost (100k), and
     * production JIT-compiled the query on every page view (34 ms of its 83 ms) and scanned every pair time
     * of every puzzle for it; estimated at 18k it runs in 20 ms (docs/features/seo/performance-2026-10.md).
     * Same rows, same order: the array keeps the snapshot's order and WITH ORDINALITY numbers it.
     */
    private const string GROUP_MEMBERS = <<<SQL
LATERAL unnest(ARRAY(
        SELECT puzzler.value
        FROM json_array_elements(pst.team -> 'puzzlers') WITH ORDINALITY AS puzzler(value, position)
        ORDER BY puzzler.position
    )) WITH ORDINALITY AS player_elem(player, ordinality)
SQL;

    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private HiddenPlayers $hiddenPlayers,
        private ResultPhotosVisibility $resultPhotosVisibility,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The camera on a leaderboard row (docs/features/result-photos.md "As built: phase 3"): how many photos of the
     * row's result the viewer would see on its result detail - whoever may edit it all of them, everybody else those
     * shown to others (ResultPhotosVisibility); 0 for nearly every row, decided by its cover column alone
     */
    private function sqlPhotosCount(string $pstAlias, string $puzzleAlias): string
    {
        $visible = $this->resultPhotosVisibility->sqlVisibleToViewer($pstAlias, $puzzleAlias);

        return "CASE WHEN {$visible} THEN 1 + (SELECT COUNT(*) FROM result_photo photo_count WHERE photo_count.puzzle_solving_time_id = {$pstAlias}.id) ELSE 0 END";
    }

    /**
     * The solo tab. An imported single person nobody has claimed yet (solo-and-relays.md §1) is listed like an
     * imported team nobody has claimed on the Pairs/Teams tabs: a PuzzleSolversGroup of one anonymous spot
     * (UnclaimedSolo) named by the sheet, with "This was me". Every other row is its player's PuzzleSolver.
     *
     * @throws PuzzleNotFound
     * @return array<PuzzleSolver|PuzzleSolversGroup>
     */
    public function soloByPuzzleId(string $puzzleId): array
    {
        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('player.id');
        $unclaimedName = UnclaimedSolo::sqlName('puzzle_solving_time');
        $photosCount = $this->sqlPhotosCount('puzzle_solving_time', 'photo_puzzle');

        $query = <<<SQL
SELECT
    puzzle_solving_time.id AS time_id,
    player.id AS player_id,
    player.name AS player_name,
    player.code AS player_code,
    player.country AS player_country,
    player.avatar AS player_avatar,
    puzzle_solving_time.puzzle_id AS puzzle_id,
    puzzle_solving_time.seconds_to_solve AS time,
    finished_at,
    puzzle_solving_time.finished_at_precision,
    puzzle_solving_time.tracked_at,
    first_attempt,
    unboxed,
    {$this->privateProfileAccess->sqlIsPrivate('player')} AS is_private,
    competition.id AS competition_id,
    competition.shortcut AS competition_shortcut,
    competition.name AS competition_name,
    competition.slug AS competition_slug,
    cs.name AS competition_series_name,
    cs.shortcut AS competition_series_shortcut,
    cs.slug AS competition_series_slug,
    ps.skill_tier,
    player.ranking_opted_out,
    (puzzle_solving_time.created_via = 'event_import') AS imported_from_event,
    {$unclaimedName} AS unclaimed_name,
    {$photosCount} AS photos_count
FROM puzzle_solving_time
JOIN puzzle photo_puzzle ON photo_puzzle.id = puzzle_solving_time.puzzle_id
-- No player on an imported single person nobody has claimed (solo-and-relays.md §1) - kept, every other solo row has one
LEFT JOIN player ON puzzle_solving_time.player_id = player.id
LEFT JOIN competition ON competition.id = puzzle_solving_time.competition_id
LEFT JOIN competition_series cs ON cs.id = COALESCE(competition.series_id, puzzle_solving_time.competition_series_id)
LEFT JOIN player_skill ps ON ps.player_id = player.id
WHERE puzzle_solving_time.puzzle_id = :puzzleId
    AND puzzle_solving_time.puzzling_type = 'solo'
    AND puzzle_solving_time.seconds_to_solve IS NOT NULL
    AND puzzle_solving_time.suspicious = false
    AND (player.id IS NOT NULL OR puzzle_solving_time.created_via = 'event_import')
    {$notHidden}
ORDER BY seconds_to_solve ASC
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'puzzleId' => $puzzleId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): PuzzleSolver|PuzzleSolversGroup {
            if ($row['player_id'] === null) {
                /** @var array{time_id: string, puzzle_id: string, time: int, finished_at: null|string, finished_at_precision: null|string, tracked_at: string, first_attempt: bool, unboxed: bool, competition_id: null|string, competition_shortcut: null|string, competition_name: null|string, competition_slug: null|string, competition_series_name: null|string, competition_series_shortcut: null|string, competition_series_slug: null|string, unclaimed_name: null|string} $row */
                return self::unclaimedSolo($row);
            }

            /**
             * @var array{
             *     time_id: string,
             *     puzzle_id: string,
             *     player_id: string,
             *     player_name: null|string,
             *     player_code: string,
             *     player_country: null|string,
             *     player_avatar: null|string,
             *     time: int,
             *     finished_at: null|string,
             *     finished_at_precision: null|string,
             *     tracked_at: string,
             *     first_attempt: bool,
             *     unboxed: bool,
             *     is_private: bool,
             *     competition_id: null|string,
             *     competition_shortcut: null|string,
             *     competition_name: null|string,
             *     competition_slug: null|string,
             *     competition_series_name: null|string,
             *     competition_series_shortcut: null|string,
             *     competition_series_slug: null|string,
             *     skill_tier: null|int,
             *     ranking_opted_out: bool,
             *     photos_count: int,
             * } $row
             */

            $row['skill_tier_name'] = $row['skill_tier'] !== null
                ? strtolower(SkillTier::from((int) $row['skill_tier'])->name)
                : null;

            return PuzzleSolver::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * @param array{time_id: string, puzzle_id: string, time: int, finished_at: null|string, finished_at_precision: null|string, tracked_at: string, first_attempt: bool, unboxed: bool, competition_id: null|string, competition_shortcut: null|string, competition_name: null|string, competition_slug: null|string, competition_series_name: null|string, competition_series_shortcut: null|string, competition_series_slug: null|string, unclaimed_name: null|string} $row
     */
    private static function unclaimedSolo(array $row): PuzzleSolversGroup
    {
        return PuzzleSolversGroup::fromDatabaseRow([
            'time_id' => $row['time_id'],
            'player_id' => null,
            'puzzle_id' => $row['puzzle_id'],
            'time' => $row['time'],
            'comment' => null,
            'team_id' => null,
            'players' => Json::encode([[
                'player_id' => null,
                'player_name' => null,
                'player_code' => null,
                'player_country' => null,
                'is_private' => false,
                'anonymous_slot' => UnclaimedSolo::slotOf($row['time_id']),
            ]]),
            'finished_at' => $row['finished_at'],
            'finished_at_precision' => $row['finished_at_precision'],
            'tracked_at' => $row['tracked_at'],
            'first_attempt' => $row['first_attempt'],
            'unboxed' => $row['unboxed'],
            'competition_id' => $row['competition_id'],
            'competition_shortcut' => $row['competition_shortcut'],
            'competition_name' => $row['competition_name'],
            'competition_slug' => $row['competition_slug'],
            'competition_series_name' => $row['competition_series_name'],
            'competition_series_shortcut' => $row['competition_series_shortcut'],
            'competition_series_slug' => $row['competition_series_slug'],
            'team_name' => $row['unclaimed_name'],
            'imported_from_event' => true,
        ]);
    }

    /**
     * @throws PuzzleNotFound
     * @return array<PuzzleSolversGroup>
     */
    public function duoByPuzzleId(string $puzzleId): array
    {
        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        $notHidden = $this->hiddenPlayers->sqlExcludeTeam('pst.team');
        $groupMembers = self::GROUP_MEMBERS;
        $eventTeamName = EventTeamName::sql('pst');
        $photosCount = $this->sqlPhotosCount('pst', 'photo_puzzle');

        $query = <<<SQL
SELECT
    pst.id AS time_id,
    pst.player_id AS player_id,
    pst.puzzle_id AS puzzle_id,
    pst.seconds_to_solve AS time,
    comment,
    pst.puzzling_team_id::varchar AS team_id,
    {$eventTeamName} AS team_name,
    (pst.created_via = 'event_import') AS imported_from_event,
    finished_at,
    pst.finished_at_precision,
    pst.tracked_at,
    first_attempt,
    pst.unboxed,
    competition.id AS competition_id,
    competition.shortcut AS competition_shortcut,
    competition.name AS competition_name,
    competition.slug AS competition_slug,
    cs.name AS competition_series_name,
    cs.shortcut AS competition_series_shortcut,
    cs.slug AS competition_series_slug,
    {$photosCount} AS photos_count,
    JSON_AGG(
        JSON_BUILD_OBJECT(
            'player_id', player_elem.player ->> 'player_id',
            'player_name', COALESCE(p.name, player_elem.player ->> 'player_name'),
            'player_code', p.code,
            'player_country', p.country,
            'player_avatar', p.avatar,
            'is_private', {$this->privateProfileAccess->sqlIsPrivate('p')},
            'skill_tier', ps_member.skill_tier,
            'ranking_opted_out', COALESCE(p.ranking_opted_out, false),
            'anonymous_slot', player_elem.player ->> 'anonymous_slot'
        ) ORDER BY player_elem.ordinality
    ) AS players
FROM
    puzzle_solving_time pst
    JOIN puzzle photo_puzzle ON photo_puzzle.id = pst.puzzle_id
    LEFT JOIN competition ON competition.id = pst.competition_id
    LEFT JOIN competition_series cs ON cs.id = COALESCE(competition.series_id, pst.competition_series_id),
    {$groupMembers}
    LEFT JOIN player p ON p.id = (player_elem.player ->> 'player_id')::UUID
    LEFT JOIN player_skill ps_member ON ps_member.player_id = p.id
WHERE
    pst.puzzle_id = :puzzleId
    AND pst.puzzling_type = 'duo'
    AND pst.seconds_to_solve IS NOT NULL
    AND pst.suspicious = false
    {$notHidden}
GROUP BY
    pst.id, time, competition.id, cs.id, photo_puzzle.id
ORDER BY time ASC
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'puzzleId' => $puzzleId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): PuzzleSolversGroup {
            /**
             * @var array{
             *     time_id: string,
             *     player_id: null|string,
             *     puzzle_id: string,
             *     time: int,
             *     comment: null|string,
             *     team_id: null|string,
             *     players: string,
             *     finished_at: null|string,
             *     finished_at_precision: null|string,
             *     tracked_at: string,
             *     first_attempt: bool,
             *     unboxed: bool,
             *     competition_id: null|string,
             *     competition_shortcut: null|string,
             *     competition_name: null|string,
             *     competition_slug: null|string,
             *     competition_series_name: null|string,
             *     competition_series_shortcut: null|string,
             *     competition_series_slug: null|string,
             *     photos_count: int,
             * } $row
             */

            return PuzzleSolversGroup::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * @throws PuzzleNotFound
     * @return array<PuzzleSolversGroup>
     */
    public function teamByPuzzleId(string $puzzleId): array
    {
        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        $notHidden = $this->hiddenPlayers->sqlExcludeTeam('pst.team');
        $groupMembers = self::GROUP_MEMBERS;
        $eventTeamName = EventTeamName::sql('pst');
        $photosCount = $this->sqlPhotosCount('pst', 'photo_puzzle');

        $query = <<<SQL
SELECT
    pst.id AS time_id,
    pst.player_id AS player_id,
    pst.puzzle_id AS puzzle_id,
    pst.seconds_to_solve AS time,
    comment,
    pst.puzzling_team_id::varchar AS team_id,
    {$eventTeamName} AS team_name,
    (pst.created_via = 'event_import') AS imported_from_event,
    finished_at,
    pst.finished_at_precision,
    pst.tracked_at,
    first_attempt,
    pst.unboxed,
    competition.id AS competition_id,
    competition.shortcut AS competition_shortcut,
    competition.name AS competition_name,
    competition.slug AS competition_slug,
    cs.name AS competition_series_name,
    cs.shortcut AS competition_series_shortcut,
    cs.slug AS competition_series_slug,
    {$photosCount} AS photos_count,
    JSON_AGG(
        JSON_BUILD_OBJECT(
            'player_id', player_elem.player ->> 'player_id',
            'player_name', COALESCE(p.name, player_elem.player ->> 'player_name'),
            'player_code', p.code,
            'player_country', p.country,
            'player_avatar', p.avatar,
            'is_private', {$this->privateProfileAccess->sqlIsPrivate('p')},
            'skill_tier', ps_member.skill_tier,
            'ranking_opted_out', COALESCE(p.ranking_opted_out, false),
            'anonymous_slot', player_elem.player ->> 'anonymous_slot'
        ) ORDER BY player_elem.ordinality
    ) AS players
FROM
    puzzle_solving_time pst
    JOIN puzzle photo_puzzle ON photo_puzzle.id = pst.puzzle_id
    LEFT JOIN competition ON competition.id = pst.competition_id
    LEFT JOIN competition_series cs ON cs.id = COALESCE(competition.series_id, pst.competition_series_id),
    {$groupMembers}
    LEFT JOIN player p ON p.id = (player_elem.player ->> 'player_id')::UUID
    LEFT JOIN player_skill ps_member ON ps_member.player_id = p.id
WHERE
    pst.puzzle_id = :puzzleId
    AND pst.puzzling_type = 'team'
    AND pst.seconds_to_solve IS NOT NULL
    AND pst.suspicious = false
    {$notHidden}
GROUP BY
    pst.id, time, competition.id, cs.id, photo_puzzle.id
ORDER BY time ASC
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'puzzleId' => $puzzleId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): PuzzleSolversGroup {
            /**
             * @var array{
             *     time_id: string,
             *     player_id: null|string,
             *     puzzle_id: string,
             *     time: int,
             *     comment: null|string,
             *     team_id: null|string,
             *     players: string,
             *     finished_at: null|string,
             *     finished_at_precision: null|string,
             *     tracked_at: string,
             *     first_attempt: bool,
             *     unboxed: bool,
             *     competition_id: null|string,
             *     competition_shortcut: null|string,
             *     competition_name: null|string,
             *     competition_slug: null|string,
             *     competition_series_name: null|string,
             *     competition_series_shortcut: null|string,
             *     competition_series_slug: null|string,
             *     photos_count: int,
             * } $row
             */

            return PuzzleSolversGroup::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * @throws PuzzleNotFound
     * @return array{solo: int, duo: int, team: int}
     */
    public function relaxCountsByPuzzleId(string $puzzleId): array
    {
        return $this->untimedCountsByPuzzleId($puzzleId)['relax'];
    }

    /**
     * The results of the puzzle without a time, in one scan: relax solves (counted under the table) and unfinished
     * results (docs/features/competitions-management/unfinished-results-plan.md) - the puzzle page loads the bottom
     * rows of unfinished results only when this counts one, so a puzzle without any costs no statement more. The
     * unfinished counts only gate: the page counts its rows from unfinishedByPuzzleId(), which leaves blocked players out.
     *
     * @throws PuzzleNotFound
     * @return array{relax: array{solo: int, duo: int, team: int}, unfinished: array{solo: int, duo: int, team: int}}
     */
    public function untimedCountsByPuzzleId(string $puzzleId): array
    {
        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        // A relax solve has no time - and is not an unfinished result, which is no solve at all (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('puzzle_solving_time');
        // A relay team's result has no time and no pieces, yet it is no relax solve of the puzzle - it is the event's
        // (IsRelayResult, solo-and-relays.md §2)
        $notRelay = IsRelayResult::notRelay('puzzle_solving_time');

        $query = <<<SQL
SELECT
    COUNT(*) FILTER (WHERE puzzling_type = 'solo' AND {$countsAsSolve}) AS solo_count,
    COUNT(*) FILTER (WHERE puzzling_type = 'duo' AND {$countsAsSolve}) AS duo_count,
    COUNT(*) FILTER (WHERE puzzling_type = 'team' AND {$countsAsSolve}) AS team_count,
    COUNT(*) FILTER (WHERE puzzling_type = 'solo' AND NOT {$countsAsSolve}) AS solo_unfinished_count,
    COUNT(*) FILTER (WHERE puzzling_type = 'duo' AND NOT {$countsAsSolve}) AS duo_unfinished_count,
    COUNT(*) FILTER (WHERE puzzling_type = 'team' AND NOT {$countsAsSolve}) AS team_unfinished_count
FROM puzzle_solving_time
WHERE puzzle_id = :puzzleId
    AND seconds_to_solve IS NULL
    AND suspicious = false
    AND {$notRelay}
SQL;

        /** @var array{solo_count: int, duo_count: int, team_count: int, solo_unfinished_count: int, duo_unfinished_count: int, team_unfinished_count: int} $row */
        $row = $this->database
            ->executeQuery($query, [
                'puzzleId' => $puzzleId,
            ])
            ->fetchAssociative();

        return [
            'relax' => [
                'solo' => (int) $row['solo_count'],
                'duo' => (int) $row['duo_count'],
                'team' => (int) $row['team_count'],
            ],
            'unfinished' => [
                'solo' => (int) $row['solo_unfinished_count'],
                'duo' => (int) $row['duo_unfinished_count'],
                'team' => (int) $row['team_unfinished_count'],
            ],
        ];
    }

    /**
     * The unfinished results of the puzzle - pieces placed when a competition round's time ran out, no time
     * (docs/features/competitions-management/unfinished-results-plan.md "Puzzle detail page"): solo, pairs and teams,
     * most pieces first. Never ranked - the page shows them after every ranked row. The same rules as the ranked
     * statements above: blocked players left out (a solo result with its player, a pair/team by its members - the
     * viewer's own groups stay), private players masked for the viewer, suspicious results nowhere. An imported event
     * result nobody has claimed yet has no tracker - its people are the anonymous slots of its team snapshot.
     *
     * @throws PuzzleNotFound
     * @return list<UnfinishedPuzzleResult>
     */
    public function unfinishedByPuzzleId(string $puzzleId): array
    {
        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        $soloNotHidden = $this->hiddenPlayers->sqlExclude('tracker.id');
        $groupNotHidden = $this->hiddenPlayers->sqlExcludeTeam('pst.team');
        $groupMembers = self::GROUP_MEMBERS;
        $tierPieces = PlayerHeader::TIER_PIECES_COUNT;
        $unclaimedSlot = UnclaimedSolo::sqlSlot('pst');
        $unclaimedName = UnclaimedSolo::sqlName('pst');
        $eventTeamName = EventTeamName::sql('pst');

        $query = <<<SQL
SELECT
    pst.id AS time_id,
    pst.player_id AS player_id,
    pst.puzzle_id AS puzzle_id,
    pst.puzzling_type,
    pst.pieces_placed,
    pst.finished_later_seconds,
    pst.time_limit_seconds,
    pst.puzzling_team_id::varchar AS team_id,
    COALESCE({$eventTeamName}, {$unclaimedName}) AS team_name,
    (pst.created_via = 'event_import') AS imported_from_event,
    pst.finished_at,
    pst.finished_at_precision,
    pst.tracked_at,
    pst.first_attempt,
    pst.unboxed,
    competition.id AS competition_id,
    competition.shortcut AS competition_shortcut,
    competition.name AS competition_name,
    competition.slug AS competition_slug,
    cs.name AS competition_series_name,
    cs.shortcut AS competition_series_shortcut,
    cs.slug AS competition_series_slug,
    CASE WHEN pst.team IS NULL THEN JSON_BUILD_ARRAY(
        JSON_BUILD_OBJECT(
            'player_id', tracker.id,
            'player_name', tracker.name,
            'player_code', tracker.code,
            'player_country', tracker.country,
            'player_avatar', tracker.avatar,
            'is_private', {$this->privateProfileAccess->sqlIsPrivate('tracker')},
            'skill_tier', (SELECT ps.skill_tier FROM player_skill ps WHERE ps.player_id = tracker.id AND ps.pieces_count = {$tierPieces}),
            'ranking_opted_out', COALESCE(tracker.ranking_opted_out, false),
            'anonymous_slot', {$unclaimedSlot}
        )
    ) ELSE members.players END AS players
FROM puzzle_solving_time pst
    LEFT JOIN player tracker ON tracker.id = pst.player_id
    LEFT JOIN competition ON competition.id = pst.competition_id
    LEFT JOIN competition_series cs ON cs.id = COALESCE(competition.series_id, pst.competition_series_id)
    LEFT JOIN LATERAL (
        SELECT JSON_AGG(
            JSON_BUILD_OBJECT(
                'player_id', player_elem.player ->> 'player_id',
                'player_name', COALESCE(p.name, player_elem.player ->> 'player_name'),
                'player_code', p.code,
                'player_country', p.country,
                'player_avatar', p.avatar,
                'is_private', {$this->privateProfileAccess->sqlIsPrivate('p')},
                'skill_tier', ps_member.skill_tier,
                'ranking_opted_out', COALESCE(p.ranking_opted_out, false),
                'anonymous_slot', player_elem.player ->> 'anonymous_slot'
            ) ORDER BY player_elem.ordinality
        ) AS players
        FROM {$groupMembers}
            LEFT JOIN player p ON p.id = (player_elem.player ->> 'player_id')::UUID
            LEFT JOIN player_skill ps_member ON ps_member.player_id = p.id AND ps_member.pieces_count = {$tierPieces}
    ) members ON pst.team IS NOT NULL
WHERE pst.puzzle_id = :puzzleId
    AND pst.pieces_placed IS NOT NULL
    AND pst.seconds_to_solve IS NULL
    AND pst.suspicious = false
    -- A solo result is its tracker's - or an imported single person's nobody has claimed (solo-and-relays.md §1); a
    -- pair/team result has its people in the snapshot (an imported one no tracker)
    AND (pst.team IS NOT NULL OR tracker.id IS NOT NULL OR pst.created_via = 'event_import')
    AND (pst.team IS NOT NULL OR (TRUE{$soloNotHidden}))
    {$groupNotHidden}
ORDER BY pst.pieces_placed DESC, pst.tracked_at ASC, pst.id ASC
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'puzzleId' => $puzzleId,
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): UnfinishedPuzzleResult {
            /**
             * @var array{
             *     time_id: string,
             *     puzzle_id: string,
             *     puzzling_type: string,
             *     player_id: null|string,
             *     players: string,
             *     pieces_placed: int,
             *     finished_later_seconds: null|int,
             *     time_limit_seconds: null|int,
             *     finished_at: null|string,
             *     finished_at_precision: null|string,
             *     tracked_at: string,
             *     first_attempt: bool,
             *     unboxed: bool,
             *     competition_id: null|string,
             *     competition_shortcut: null|string,
             *     competition_name: null|string,
             *     competition_slug: null|string,
             *     competition_series_name: null|string,
             *     competition_series_shortcut: null|string,
             *     competition_series_slug: null|string,
             *     team_id: null|string,
             *     team_name: null|string,
             *     imported_from_event: null|bool,
             * } $row
             */

            return UnfinishedPuzzleResult::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * The relax solves of the puzzle - solved, no time (docs/features/relax-solves.md "Puzzle page, who solved it
     * relaxed"): solo, pairs and teams, newest first, undated last. Never ranked - the page lists them after the
     * leaderboard. The rows the relax count of untimedCountsByPuzzleId() counts, under the rules of the ranked statements:
     * blocked players left out (a solo solve with its player, a pair/team by its members - the viewer's own groups stay),
     * private players masked for the viewer, suspicious results nowhere, relay results not the puzzle's.
     *
     * @throws PuzzleNotFound
     * @return list<RelaxPuzzleSolve>
     */
    public function relaxByPuzzleId(string $puzzleId): array
    {
        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        $soloNotHidden = $this->hiddenPlayers->sqlExclude('tracker.id');
        $groupNotHidden = $this->hiddenPlayers->sqlExcludeTeam('pst.team');
        $groupMembers = self::GROUP_MEMBERS;
        $tierPieces = PlayerHeader::TIER_PIECES_COUNT;
        $unclaimedSlot = UnclaimedSolo::sqlSlot('pst');
        $unclaimedName = UnclaimedSolo::sqlName('pst');
        $eventTeamName = EventTeamName::sql('pst');
        $countsAsSolve = CountsAsSolve::condition('pst');
        $notRelay = IsRelayResult::notRelay('pst');

        $query = <<<SQL
SELECT
    pst.id AS time_id,
    pst.player_id AS player_id,
    pst.puzzle_id AS puzzle_id,
    pst.puzzling_type,
    pst.puzzling_team_id::varchar AS team_id,
    COALESCE({$eventTeamName}, {$unclaimedName}) AS team_name,
    pst.finished_at,
    pst.finished_at_precision,
    pst.tracked_at,
    pst.first_attempt,
    pst.unboxed,
    (pst.finished_puzzle_photo IS NOT NULL) AS has_photo,
    CASE WHEN pst.team IS NULL THEN JSON_BUILD_ARRAY(
        JSON_BUILD_OBJECT(
            'player_id', tracker.id,
            'player_name', tracker.name,
            'player_code', tracker.code,
            'player_country', tracker.country,
            'player_avatar', tracker.avatar,
            'is_private', {$this->privateProfileAccess->sqlIsPrivate('tracker')},
            'skill_tier', (SELECT ps.skill_tier FROM player_skill ps WHERE ps.player_id = tracker.id AND ps.pieces_count = {$tierPieces}),
            'ranking_opted_out', COALESCE(tracker.ranking_opted_out, false),
            'anonymous_slot', {$unclaimedSlot}
        )
    ) ELSE members.players END AS players
FROM puzzle_solving_time pst
    LEFT JOIN player tracker ON tracker.id = pst.player_id
    LEFT JOIN LATERAL (
        SELECT JSON_AGG(
            JSON_BUILD_OBJECT(
                'player_id', player_elem.player ->> 'player_id',
                'player_name', COALESCE(p.name, player_elem.player ->> 'player_name'),
                'player_code', p.code,
                'player_country', p.country,
                'player_avatar', p.avatar,
                'is_private', {$this->privateProfileAccess->sqlIsPrivate('p')},
                'skill_tier', ps_member.skill_tier,
                'ranking_opted_out', COALESCE(p.ranking_opted_out, false),
                'anonymous_slot', player_elem.player ->> 'anonymous_slot'
            ) ORDER BY player_elem.ordinality
        ) AS players
        FROM {$groupMembers}
            LEFT JOIN player p ON p.id = (player_elem.player ->> 'player_id')::UUID
            LEFT JOIN player_skill ps_member ON ps_member.player_id = p.id AND ps_member.pieces_count = {$tierPieces}
    ) members ON pst.team IS NOT NULL
WHERE pst.puzzle_id = :puzzleId
    AND pst.seconds_to_solve IS NULL
    AND {$countsAsSolve}
    AND {$notRelay}
    AND pst.suspicious = false
    -- A solo solve is its tracker's - or an imported single person's nobody has claimed (solo-and-relays.md §1); a
    -- pair/team solve has its people in the snapshot (an imported one no tracker)
    AND (pst.team IS NOT NULL OR tracker.id IS NOT NULL OR pst.created_via = 'event_import')
    AND (pst.team IS NOT NULL OR (TRUE{$soloNotHidden}))
    {$groupNotHidden}
ORDER BY pst.finished_at DESC NULLS LAST, pst.tracked_at DESC, pst.id DESC
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'puzzleId' => $puzzleId,
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): RelaxPuzzleSolve {
            /**
             * @var array{
             *     time_id: string,
             *     puzzle_id: string,
             *     puzzling_type: string,
             *     player_id: null|string,
             *     players: string,
             *     finished_at: null|string,
             *     finished_at_precision: null|string,
             *     tracked_at: string,
             *     first_attempt: bool,
             *     unboxed: bool,
             *     has_photo: bool,
             *     team_id: null|string,
             *     team_name: null|string,
             * } $row
             */

            return RelaxPuzzleSolve::fromDatabaseRow($row);
        }, $data);
    }
}
