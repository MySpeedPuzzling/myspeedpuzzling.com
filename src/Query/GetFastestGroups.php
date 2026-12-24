<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\LeaderboardSlice;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\TimesBoardGuestCache;
use SpeedPuzzling\Web\Services\TimesBoardSnapshot;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\TimesLeaderboardSql;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\TimesBoardFilter;
use SpeedPuzzling\Web\Value\SkillTier;
use SpeedPuzzling\Web\Value\PiecesRange;

readonly final class GetFastestGroups
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private TimesBoardGuestCache $guestCache,
        private TimesBoardSnapshot $snapshot,
    ) {
    }

    /**
     * The fastest $howManyPlayers teams without a viewer - the rows of window()
     *
     * @return list<SolvedPuzzle>
     */
    public function perPiecesCount(int $piecesCount, int $howManyPlayers, null|CountryCode $countryCode): array
    {
        return $this->window($piecesCount, $countryCode, $howManyPlayers)->rows;
    }

    /**
     * One board in one statement: the top $limit teams and the viewer's own row with $above rows above it and $below
     * rows below it (Value\LeaderboardWindow::rowsToLoad()), each with its shared rank, plus the viewer's position line
     * (docs/features/xp-levels/ux-polish/design-spec.md §4). The viewer's own row is the best of the teams they are in,
     * like on the puzzle page; their other teams are highlighted wherever they are shown.
     *
     * One row per team - the exact set of people (puzzling_team), whatever order they were entered in - with its best
     * time: each team's best by a hash aggregate, the teams that have a public member (and one from the country), ranked
     * by a window over those bests, then one time with that best for the shown teams only. The country narrows the list
     * before the ranking, so a country sees all of its teams and a rank is the rank in it. Equal bests share the rank
     * and are ordered by the team id; a team's equal best times show the earliest.
     *
     * $range (1-based positions, both included): only those rows of the board, plus the first one for the gap to the
     * leader - what the full board's "Show more" and gap row add (LadderRowsController), instead of the window
     *
     * @param null|array{from: int, to: int} $range
     * @return LeaderboardSlice<SolvedPuzzle>
     */
    public function window(
        int $piecesCount,
        null|CountryCode $countryCode,
        int $limit,
        int $above = 0,
        int $below = 0,
        null|string $viewerPlayerId = null,
        null|array $range = null,
        TimesBoardFilter $filter = new TimesBoardFilter(),
    ): LeaderboardSlice {
        // Records' period / first tries / unboxed (TimesBoardFilter): in the aggregate and in the pick of the shown time
        $filterSql = $filter->sql('pst');
        $notHidden = $this->hiddenPlayers->sqlExcludeTeam('pst.team');

        // Who stands on the board, read now - for the shared snapshot's entries too: a team with a public member (and
        // one from the country when one is picked)
        $onBoard = static fn (string $entry): string => 'EXISTS (SELECT 1 FROM puzzling_team_member ptm INNER JOIN player member_player ON member_player.id = ptm.player_id WHERE ptm.team_id = ' . $entry . ' AND member_player.is_private = false)'
            . ($countryCode !== null ? ' AND EXISTS (SELECT 1 FROM puzzling_team_member ptm INNER JOIN player member_player ON member_player.id = ptm.player_id WHERE ptm.team_id = ' . $entry . ' AND member_player.country = :countryCode)' : '');
        $viewerTeams = 'SELECT viewer_team.team_id FROM puzzling_team_member viewer_team WHERE viewer_team.player_id = CAST(:viewerPlayerId AS UUID)';
        // Each team's best by a hash aggregate, the per-team filters only then. $only narrows it to one entry (a fresh
        // one over the shared snapshot)
        $pool = static fn (string $best, string $only): string => <<<SQL
        SELECT
            pst.puzzling_team_id AS entry_id,
            {$best}
        FROM puzzle_solving_time pst
        INNER JOIN puzzle ON puzzle.id = pst.puzzle_id
        WHERE puzzle.pieces_count BETWEEN :piecesMin AND :piecesMax
            AND pst.puzzling_type = 'team'
            AND pst.seconds_to_solve > 0
            AND pst.suspicious = false
            {$notHidden}
            {$only}
            {$filterSql}
        GROUP BY pst.puzzling_team_id
SQL;
        $bestTimes = static fn (string $only): string => <<<SQL
    SELECT team_best.entry_id, team_best.best_seconds
    FROM (
{$pool('MIN(pst.seconds_to_solve) AS best_seconds', $only)}
    ) team_best
    WHERE {$onBoard('team_best.entry_id')}
SQL;

        $board = TimesLeaderboardSql::board('board.entry_id IN (' . $viewerTeams . ')', $range !== null);
        $select = TimesLeaderboardSql::selectWithOwn('player_data');

        $statement = fn (string $bestTimesBody): string => <<<SQL
WITH BestTimes AS (
{$bestTimesBody}
),
{$board},
candidate_times AS (
    SELECT DISTINCT ON (pst.puzzling_team_id)
        pst.id,
        shown.rank,
        shown.position,
        shown.total,
        shown.closest_faster
    FROM shown
    INNER JOIN puzzle_solving_time pst ON pst.puzzling_team_id = shown.entry_id
        AND pst.seconds_to_solve = shown.best_seconds
    INNER JOIN puzzle ON puzzle.id = pst.puzzle_id
    WHERE puzzle.pieces_count BETWEEN :piecesMin AND :piecesMax
        AND pst.puzzling_type = 'team'
        AND pst.suspicious = false
        {$filterSql}
    ORDER BY pst.puzzling_team_id, COALESCE(pst.finished_at, pst.tracked_at), pst.id
),
player_data AS (
    SELECT
        puzzle.id AS puzzle_id,
        puzzle.name AS puzzle_name,
        puzzle.alternative_names AS puzzle_alternative_names,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
        puzzle.pieces_count,
        pst.comment,
        pst.tracked_at,
        pst.finished_at,
        pst.finished_at_precision,
        pst.finished_puzzle_photo,
        pst.seconds_to_solve AS time,
        player.name AS player_name,
        player.code AS player_code,
        player.country AS player_country,
        player.id AS player_id,
        manufacturer.name AS manufacturer_name,
        puzzle.identification_number AS puzzle_identification_number,
        pst.id AS time_id,
        pst.puzzling_team_id::varchar AS team_id,
        pst.first_attempt,
        pst.unboxed,
        {$this->privateProfileAccess->sqlIsPrivate('player')} AS is_private,
        competition.id AS competition_id,
        competition.shortcut AS competition_shortcut,
        competition.slug AS competition_slug,
        cs.name AS competition_series_name,
        cs.shortcut AS competition_series_shortcut,
        cs.slug AS competition_series_slug,
        competition.name AS competition_name,
        ps_main.skill_tier,
        player.ranking_opted_out,
        ct.rank,
        ct.position,
        ct.total,
        ct.closest_faster,
        JSON_AGG(
            JSON_BUILD_OBJECT(
                'player_id', player_elem.player ->> 'player_id',
                'player_name', COALESCE(p.name, player_elem.player ->> 'player_name'),
                'player_code', p.code,
                'player_country', p.country,
                'player_avatar', p.avatar,
                'anonymous_slot', player_elem.player ->> 'anonymous_slot',
                'is_private', {$this->privateProfileAccess->sqlIsPrivate('p')},
                'skill_tier', ps_member.skill_tier,
                'ranking_opted_out', COALESCE(p.ranking_opted_out, false)
            ) ORDER BY player_elem.ordinality
        ) AS players
    FROM candidate_times ct
    INNER JOIN puzzle_solving_time pst ON pst.id = ct.id
    INNER JOIN puzzle ON puzzle.id = pst.puzzle_id
    INNER JOIN player ON pst.player_id = player.id
    INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
    LEFT JOIN competition ON pst.competition_id = competition.id
    LEFT JOIN competition_series cs ON cs.id = COALESCE(competition.series_id, pst.competition_series_id)
    LEFT JOIN player_skill ps_main ON ps_main.player_id = player.id,
    LATERAL json_array_elements(pst.team -> 'puzzlers') WITH ORDINALITY AS player_elem(player, ordinality)
    LEFT JOIN player p ON p.id = (player_elem.player ->> 'player_id')::UUID
    LEFT JOIN player_skill ps_member ON ps_member.player_id = p.id
    GROUP BY puzzle.id, player.id, manufacturer.id, pst.id, competition.id, cs.id, ps_main.skill_tier, ct.rank, ct.position, ct.total, ct.closest_faster
)
{$select}
SQL;

        // A guest (no viewer, nobody blocked) gets the same rows as every other guest - cached for a minute
        $data = $this->guestCache->rows(
            // A range (the full board's added rows) is not kept: its numbers come from the page, and the snapshot makes it cheap
            $viewerPlayerId === null && $notHidden === '' && $range === null,
            implode('|', ['groups', $piecesCount, $countryCode->name ?? '', $limit, $above, $below, $filter->cacheKey()]),
            function () use ($pool, $onBoard, $bestTimes, $statement, $viewerTeams, $notHidden, $piecesCount, $countryCode, $limit, $above, $below, $viewerPlayerId, $range, $filter): array {
                // Nobody hidden: every team's best comes from the shared snapshot, the changed ones and the viewer's live
                $snapshot = $this->snapshot->bestTimes(
                    // The snapshot keeps the unfiltered bests only
                    $notHidden === '' && $filter->isEmpty(),
                    implode('|', ['groups', $piecesCount]),
                    fn (): array => $this->database
                        ->executeQuery($pool(TimesBoardSnapshot::BEST_SQL, ''), PiecesRange::classParameters($piecesCount))
                        ->fetchAllAssociative(),
                );
                $bestTimesBody = match (true) {
                    $snapshot === null => $bestTimes(''),
                    $snapshot['built'] => TimesLeaderboardSql::bestTimesFromNewSnapshot($onBoard('kept.entry_id')),
                    default => TimesLeaderboardSql::bestTimesFromSnapshot(
                        "cur.puzzling_team_id = snapshot.entry_id AND cur.puzzling_type = 'team'",
                        "SELECT pst.puzzling_team_id AS entry_id FROM puzzle_solving_time pst WHERE pst.tracked_at > CAST(:snapshotSince AS timestamp) AND pst.puzzling_type = 'team' AND pst.puzzling_team_id IS NOT NULL"
                        . ($viewerPlayerId !== null ? ' UNION ALL ' . $viewerTeams : ''),
                        $onBoard('kept.entry_id'),
                        $bestTimes('AND pst.puzzling_team_id = fresh.entry_id'),
                    ),
                };

                return $this->database
                    ->executeQuery($statement($bestTimesBody), $filter->parameters() + PiecesRange::classParameters($piecesCount) + [
                        'countryCode' => $countryCode?->name,
                        'limit' => max(1, $limit),
                        'above' => max(0, $above),
                        'below' => max(0, $below),
                        'rangeFrom' => $range['from'] ?? null,
                        'rangeTo' => $range['to'] ?? null,
                        'viewerPlayerId' => $viewerPlayerId,
                        'milestones' => TimesLeaderboardSql::milestones(),
                        'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                        'snapshotEntries' => $snapshot['entries'] ?? null,
                        'snapshotSeconds' => $snapshot['seconds'] ?? null,
                        'snapshotTimes' => $snapshot['times'] ?? null,
                        'snapshotSince' => $snapshot['since'] ?? null,
                    ])
                    ->fetchAllAssociative();
            },
        );

        return TimesLeaderboardSql::slice($data, static function (array $row): SolvedPuzzle {
            /** @var array{
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_alternative_names: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     time: int,
             *     player_name: null|string,
             *     player_code: string,
             *     player_country: null|string,
             *     player_id: string,
             *     solved_times: int,
             *     manufacturer_name: string,
             *     time_id: string,
             *     finished_puzzle_photo: null|string,
             *     tracked_at: string,
             *     pieces_count: int,
             *     comment: null|string,
             *     puzzle_identification_number: null|string,
             *     finished_at: null|string,
             *     finished_at_precision: null|string,
             *     first_attempt: bool,
             *     unboxed: bool,
             *     is_private: bool,
             *     competition_id: null|string,
             *     competition_name: null|string,
             *     competition_shortcut: null|string,
             *     competition_slug: null|string,
             *     competition_series_name: null|string,
             *     competition_series_shortcut: null|string,
             *     competition_series_slug: null|string,
             *     skill_tier: null|int,
             *     ranking_opted_out: bool,
             * } $row
             */

            $row['skill_tier_name'] = $row['skill_tier'] !== null
                ? strtolower(SkillTier::from((int) $row['skill_tier'])->name)
                : null;

            return SolvedPuzzle::fromDatabaseRow($row);
        });
    }
}
