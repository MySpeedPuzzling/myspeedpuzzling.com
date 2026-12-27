<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Nette\Utils\Json;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Component\PlayerHeader;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Results\RecentActivityItem;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\EventResultsImport\EventTeamName;
use SpeedPuzzling\Web\Value\SkillTier;

readonly final class GetRecentActivity
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    /**
     * The player's newest times, tracked by them or as a group member.
     *
     * The two ways in are read apart - the newest of their own times from custom_pst_player_tracked_at, the newest
     * group times from custom_pst_team_puzzlers_gin - and only those (at most 2 x limit) are joined and sorted. With one
     * `player_id = … OR team @> …` condition no index answers the OR in tracked_at order, so the planner walked the
     * tracked_at index backwards filtering every time: the whole table (565k rows, 0.5-0.9 s on production 2026-10-26)
     * for a player with fewer than limit times, and far back for one who has not tracked lately.
     *
     * By the day solved, for somebody else's profile: no index has that order, so it is sorted from all the player's own times
     * (a few ms for the busiest).
     *
     * @throws PlayerNotFound
     * @return array<RecentActivityItem>
     */
    public function forPlayer(string $playerId, int $limit, bool $byDaySolved = false): array
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $notHidden = $this->notHidden('puzzle_solving_time');

        $order = ($byDaySolved ? 'COALESCE(puzzle_solving_time.finished_at, puzzle_solving_time.tracked_at) DESC, ' : '')
            . 'puzzle_solving_time.tracked_at DESC, puzzle_solving_time.id DESC';

        $query = <<<SQL
WITH matched AS MATERIALIZED (
    (
        SELECT puzzle_solving_time.id
        FROM puzzle_solving_time
        WHERE puzzle_solving_time.player_id = :playerId
            {$notHidden}
        ORDER BY {$order}
        LIMIT :limit
    )
    UNION
    (
        SELECT puzzle_solving_time.id
        FROM puzzle_solving_time
        WHERE puzzle_solving_time.team IS NOT NULL
            AND (puzzle_solving_time.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
            {$notHidden}
        ORDER BY {$order}
        LIMIT :limit
    )
),
-- The listed times with what is joined per row; the brand, the skill tier, the members and the event are looked up
-- after the limit, outside the join search
listed AS MATERIALIZED (
    SELECT
        {$this->listedColumns()}
    FROM matched
    INNER JOIN puzzle_solving_time ON puzzle_solving_time.id = matched.id
    INNER JOIN puzzle ON puzzle.id = puzzle_solving_time.puzzle_id
    INNER JOIN player ON puzzle_solving_time.player_id = player.id
    -- The brand was an inner join and puzzle.manufacturer_id is nullable: a time of a puzzle without one is left out
    WHERE puzzle.manufacturer_id IS NOT NULL
    ORDER BY {$order}
    LIMIT :limit
)
{$this->selectFromListed($byDaySolved)}
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'limit' => $limit,
                'playerId' => $playerId,
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): RecentActivityItem {
            /**
             * @var array{
             *     time_id: string,
             *     player_id: string,
             *     player_name: null|string,
             *     player_code: string,
             *     player_country: null|string,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     manufacturer_name: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     time: null|int,
             *     pieces_count: int,
             *     comment: null|string,
             *     tracked_at: string,
             *     finished_puzzle_photo: null|string,
             *     team_id: null|string,
             *     puzzle_identification_number: null|string,
             *     finished_at: null|string,
             *     finished_at_precision: null|string,
             *     first_attempt: bool,
             *     unboxed: bool,
             *     suspicious: bool,
             *     is_private: bool,
             *     competition_id: null|string,
             *     competition_name: null|string,
             *     competition_shortcut: null|string,
             *     competition_slug: null|string,
             *     competition_series_name: null|string,
             *     competition_series_shortcut: null|string,
             *     competition_series_slug: null|string,
             *     players: null|string,
             *     skill_tier: null|int,
             *     ranking_opted_out: bool,
             * } $row
             */

            $row['skill_tier_name'] = $row['skill_tier'] !== null
                ? strtolower(SkillTier::from((int) $row['skill_tier'])->name)
                : null;

            return RecentActivityItem::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * @return array<RecentActivityItem>
     */
    public function latest(int $limit): array
    {
        $notHidden = $this->notHidden('puzzle_solving_time');

        $query = <<<SQL
WITH listed AS MATERIALIZED (
    SELECT
        {$this->listedColumns()}
    FROM puzzle_solving_time
    INNER JOIN puzzle ON puzzle.id = puzzle_solving_time.puzzle_id
    INNER JOIN player ON puzzle_solving_time.player_id = player.id
    WHERE {$this->privateProfileAccess->sqlIsPublic('player')}
        AND puzzle_solving_time.suspicious = false
        -- The brand was an inner join and puzzle.manufacturer_id is nullable: a time of a puzzle without one is left out
        AND puzzle.manufacturer_id IS NOT NULL
        {$notHidden}
    ORDER BY puzzle_solving_time.tracked_at DESC, puzzle_solving_time.id DESC
    LIMIT :limit
)
{$this->selectFromListed()}
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'limit' => $limit,
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): RecentActivityItem {
            /**
             * @var array{
             *     time_id: string,
             *     player_id: string,
             *     player_name: null|string,
             *     player_code: string,
             *     player_country: null|string,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     manufacturer_name: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     time: null|int,
             *     pieces_count: int,
             *     comment: null|string,
             *     tracked_at: string,
             *     finished_puzzle_photo: null|string,
             *     team_id: null|string,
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
             *     players: null|string,
             *     skill_tier: null|int,
             *     ranking_opted_out: bool,
             * } $row
             */

            $row['skill_tier_name'] = $row['skill_tier'] !== null
                ? strtolower(SkillTier::from((int) $row['skill_tier'])->name)
                : null;

            return RecentActivityItem::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * Times of the player's favorite players, solo or as team members.
     *
     * The favorites are read first and passed in as values, one containment document per favorite:
     * that way the planner sees who they are and picks the plan per viewer. Active favorites fill the
     * limit within the newest few hundred times (walking tracked_at backwards), while for quiet ones
     * the player_id and custom_pst_team_puzzlers_gin indexes fetch their few times directly - when
     * the favorites came from a CTE, every viewer got the backwards walk, through the whole table for
     * favorites without 20 recent times (~390 ms, and an EXISTS over jsonb_array_elements() that no
     * index can answer).
     *
     * @return array<RecentActivityItem>
     */
    public function ofPlayerFavorites(int $limit, string $playerId): array
    {
        /** @var list<string> $favoritePlayerIds */
        $favoritePlayerIds = $this->database
            ->executeQuery(
                'SELECT favorite_player_id::UUID FROM player CROSS JOIN LATERAL json_array_elements_text(favorite_players) AS favorite_player_id WHERE id = :playerId',
                ['playerId' => $playerId],
            )
            ->fetchFirstColumn();

        if ($favoritePlayerIds === []) {
            return [];
        }

        $favoritePuzzlers = array_map(
            static fn (string $favoritePlayerId): string => Json::encode([['player_id' => $favoritePlayerId]]),
            $favoritePlayerIds,
        );

        $notHidden = $this->notHidden('pst');

        $query = <<<SQL
WITH filtered_puzzle_solving_time AS (
    SELECT
        pst.id
    FROM
        puzzle_solving_time pst
    WHERE
        pst.suspicious = false
        AND (
            pst.player_id IN (:favoritePlayerIds){$notHidden}
            OR (pst.team IS NOT NULL AND (pst.team::jsonb -> 'puzzlers') @> ANY(ARRAY[:favoritePuzzlers]::jsonb[]){$notHidden})
        )
    ORDER BY pst.tracked_at DESC, pst.id DESC
    LIMIT :limit
)
SELECT
    pst.id as time_id,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    pst.seconds_to_solve AS time,
    pst.pieces_placed,
    pst.finished_later_seconds,
    pst.time_limit_seconds,
    pst.player_id AS player_id,
    player.name AS player_name,
    player.code AS player_code,
    player.country AS player_country,
    player.avatar AS player_avatar,
    puzzle.pieces_count,
    pst.comment,
    manufacturer.name AS manufacturer_name,
    puzzle.identification_number AS puzzle_identification_number,
    pst.tracked_at AS tracked_at,
    pst.finished_at,
    pst.finished_at_precision,
    pst.finished_puzzle_photo AS finished_puzzle_photo,
    pst.puzzling_team_id::varchar AS team_id,
    first_attempt,
    pst.unboxed,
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
    CASE WHEN pst.team IS NOT NULL THEN
        (SELECT JSON_AGG(JSON_BUILD_OBJECT(
            'player_id', elem.player ->> 'player_id',
            'player_name', COALESCE(p.name, elem.player ->> 'player_name'),
            'player_code', p.code,
            'player_country', p.country,
            'player_avatar', p.avatar,
            'is_private', {$this->privateProfileAccess->sqlIsPrivate('p')},
            'skill_tier', ps_m.skill_tier,
            'ranking_opted_out', COALESCE(p.ranking_opted_out, false),
            'anonymous_slot', elem.player ->> 'anonymous_slot'
        ) ORDER BY elem.ordinality)
        FROM json_array_elements(pst.team -> 'puzzlers') WITH ORDINALITY AS elem(player, ordinality)
        LEFT JOIN player p ON p.id = (elem.player ->> 'player_id')::UUID
        LEFT JOIN player_skill ps_m ON ps_m.player_id = p.id)
    ELSE NULL END AS players,
    COALESCE(pst.created_via = 'event_import', false) AS imported_from_event,
    {$this->relayColumns('pst')}
FROM
    filtered_puzzle_solving_time fpt
INNER JOIN puzzle_solving_time pst ON pst.id = fpt.id
INNER JOIN puzzle ON puzzle.id = pst.puzzle_id
INNER JOIN player ON pst.player_id = player.id
INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
LEFT JOIN competition ON competition.id = pst.competition_id
LEFT JOIN competition_series cs ON cs.id = COALESCE(competition.series_id, pst.competition_series_id)
LEFT JOIN player_skill ps ON ps.player_id = player.id
LEFT JOIN relay_result ON relay_result.id = pst.relay_result_id
WHERE {$this->privateProfileAccess->sqlIsPublic('player')}
ORDER BY pst.tracked_at DESC, pst.id DESC
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'limit' => $limit,
                'favoritePlayerIds' => $favoritePlayerIds,
                'favoritePuzzlers' => $favoritePuzzlers,
            ], [
                'favoritePlayerIds' => ArrayParameterType::STRING,
                'favoritePuzzlers' => ArrayParameterType::STRING,
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): RecentActivityItem {
            /**
             * @var array{
             *     time_id: string,
             *     player_id: string,
             *     player_name: null|string,
             *     player_code: string,
             *     player_country: null|string,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     manufacturer_name: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     time: null|int,
             *     pieces_count: int,
             *     comment: null|string,
             *     tracked_at: string,
             *     finished_puzzle_photo: null|string,
             *     team_id: null|string,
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
             *     players: null|string,
             *     skill_tier: null|int,
             *     ranking_opted_out: bool,
             * } $row
             */

            $row['skill_tier_name'] = $row['skill_tier'] !== null
                ? strtolower(SkillTier::from((int) $row['skill_tier'])->name)
                : null;

            return RecentActivityItem::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * A relay team's result (docs/features/event-results-import/solo-and-relays.md §2): the team's total, how many puzzles
     * the relay had, and the round that ranks it - the row's link (the result detail of the puzzle leaves relay results
     * out). Like GetPlayerSolvedPuzzles: expects `LEFT JOIN relay_result ON relay_result.id = <alias>.relay_result_id`
     * and `<alias>.competition_round_id`; NULL / 0 for every other result, which reads no extra row - after the limit, in
     * the same statement.
     */
    private function relayColumns(string $alias): string
    {
        return <<<SQL
relay_result.seconds AS relay_total_seconds,
    CASE WHEN {$alias}.relay_result_id IS NOT NULL THEN (SELECT COUNT(*) FROM puzzle_solving_time leg WHERE leg.relay_result_id = {$alias}.relay_result_id) ELSE 0 END AS relay_puzzle_count,
    CASE WHEN {$alias}.relay_result_id IS NOT NULL THEN (SELECT round.slug FROM competition_round round WHERE round.id = {$alias}.competition_round_id) END AS relay_round_slug
SQL;
    }

    /**
     * Columns of `listed`: the time, its puzzle and its tracker (joined as `puzzle_solving_time`, `puzzle`, `player`)
     */
    private function listedColumns(): string
    {
        return <<<SQL
puzzle_solving_time.id AS time_id,
        puzzle.id AS puzzle_id,
        puzzle.name AS puzzle_name,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
        puzzle_solving_time.seconds_to_solve AS time,
        puzzle_solving_time.pieces_placed,
        puzzle_solving_time.finished_later_seconds,
        puzzle_solving_time.time_limit_seconds,
        puzzle_solving_time.player_id,
        player.name AS player_name,
        player.code AS player_code,
        player.country AS player_country,
        player.avatar AS player_avatar,
        puzzle.pieces_count,
        puzzle_solving_time.comment,
        puzzle.manufacturer_id,
        puzzle.identification_number AS puzzle_identification_number,
        puzzle_solving_time.tracked_at,
        puzzle_solving_time.finished_at,
        puzzle_solving_time.finished_at_precision,
        puzzle_solving_time.finished_puzzle_photo,
        puzzle_solving_time.puzzling_team_id::varchar AS team_id,
        puzzle_solving_time.first_attempt,
        puzzle_solving_time.unboxed,
        puzzle_solving_time.suspicious,
        -- Already masked for the viewer (PrivateProfileAccess)
        {$this->privateProfileAccess->sqlIsPrivate('player')} AS is_private_for_viewer,
        player.ranking_opted_out,
        puzzle_solving_time.competition_id,
        puzzle_solving_time.competition_series_id,
        puzzle_solving_time.team,
        COALESCE(puzzle_solving_time.created_via = 'event_import', false) AS imported_from_event,
        puzzle_solving_time.relay_result_id,
        puzzle_solving_time.competition_round_id
SQL;
    }

    /**
     * The feed rows of the times in `listed`, newest first. Brand, skill tier and members are lookups by key and the
     * event is joined by primary key - none of them can add or drop a row, so doing them after the limit lists the
     * same rows. The skill tier is the one at PlayerHeader::TIER_PIECES_COUNT pieces: player_skill is unique per player
     * and pieces count.
     */
    private function selectFromListed(bool $byDaySolved = false): string
    {
        $tierPieces = PlayerHeader::TIER_PIECES_COUNT;
        $teamName = EventTeamName::sql('named');
        $daySolved = $byDaySolved ? 'COALESCE(listed.finished_at, listed.tracked_at) DESC, ' : '';

        return <<<SQL
SELECT
    listed.time_id,
    listed.puzzle_id,
    listed.puzzle_name,
    listed.puzzle_image,
    listed.puzzle_image_ratio,
    listed.time,
    listed.pieces_placed,
    listed.finished_later_seconds,
    listed.time_limit_seconds,
    listed.player_id,
    listed.player_name,
    listed.player_code,
    listed.player_country,
    listed.player_avatar,
    listed.pieces_count,
    listed.comment,
    (SELECT manufacturer.name FROM manufacturer WHERE manufacturer.id = listed.manufacturer_id) AS manufacturer_name,
    listed.puzzle_identification_number,
    listed.tracked_at,
    listed.finished_at,
    listed.finished_at_precision,
    listed.finished_puzzle_photo,
    listed.team_id,
    -- By primary key, after the limit, only for a pair or team
    CASE WHEN listed.team_id IS NOT NULL THEN (SELECT {$teamName} FROM puzzle_solving_time named WHERE named.id = listed.time_id) END AS team_name,
    listed.first_attempt,
    listed.unboxed,
    listed.suspicious,
    listed.is_private_for_viewer AS is_private,
    competition.id AS competition_id,
    competition.shortcut AS competition_shortcut,
    competition.name AS competition_name,
    competition.slug AS competition_slug,
    cs.name AS competition_series_name,
    cs.shortcut AS competition_series_shortcut,
    cs.slug AS competition_series_slug,
    (SELECT ps.skill_tier FROM player_skill ps WHERE ps.player_id = listed.player_id AND ps.pieces_count = {$tierPieces}) AS skill_tier,
    listed.ranking_opted_out,
    CASE WHEN listed.team IS NOT NULL THEN
        (SELECT JSON_AGG(JSON_BUILD_OBJECT(
            'player_id', elem.player ->> 'player_id',
            'player_name', COALESCE(p.name, elem.player ->> 'player_name'),
            'player_code', p.code,
            'player_country', p.country,
            'player_avatar', p.avatar,
            'is_private', {$this->privateProfileAccess->sqlIsPrivate('p')},
            'skill_tier', ps_m.skill_tier,
            'ranking_opted_out', COALESCE(p.ranking_opted_out, false),
            'anonymous_slot', elem.player ->> 'anonymous_slot'
        ) ORDER BY elem.ordinality)
        FROM json_array_elements(listed.team -> 'puzzlers') WITH ORDINALITY AS elem(player, ordinality)
        LEFT JOIN player p ON p.id = (elem.player ->> 'player_id')::UUID
        LEFT JOIN player_skill ps_m ON ps_m.player_id = p.id AND ps_m.pieces_count = {$tierPieces})
    ELSE NULL END AS players,
    listed.imported_from_event,
    {$this->relayColumns('listed')}
FROM listed
LEFT JOIN competition ON competition.id = listed.competition_id
LEFT JOIN competition_series cs ON cs.id = COALESCE(competition.series_id, listed.competition_series_id)
LEFT JOIN relay_result ON relay_result.id = listed.relay_result_id
ORDER BY {$daySolved}listed.tracked_at DESC, listed.time_id DESC
SQL;
    }

    /**
     * A row is a solo time or a group time. Solo: hidden with its player. Group: by its members
     * alone - the tracker is one of them, and excluding by tracker as well would take away the
     * viewer's own group times that a hidden player happened to track.
     */
    private function notHidden(string $timeAlias): string
    {
        return $this->hiddenPlayers->sqlExclude("(CASE WHEN {$timeAlias}.team IS NULL THEN {$timeAlias}.player_id END)")
            . $this->hiddenPlayers->sqlExcludeTeam("{$timeAlias}.team");
    }
}
