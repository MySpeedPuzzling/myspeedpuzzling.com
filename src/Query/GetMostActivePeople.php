<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\MostActivePeople;
use SpeedPuzzling\Web\Results\MostActivePerson;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Value\CommunityPeriod;
use SpeedPuzzling\Web\Value\CommunityScope;
use SpeedPuzzling\Web\Value\MostActiveKind;

/**
 * Most active on the Community page (docs/features/home-feed/phase-1-community.md): the people with the most finished
 * results in each period - every result they took part in, solo, pair or team - in the world or one country. One
 * statement over the precomputed community_player_stats; the moments of Week and Month (player_moment) are read for
 * just the listed people.
 *
 * Public profiles only, for everybody: nobody is ranked differently for different viewers. Players the viewer hides
 * are filtered inside each ranked list, so the ranks close up (docs/features/player-blocklist.md).
 *
 * The page reads it through CommunityPeopleLists (a shared cache of rows(), refreshed with the community stats cron);
 * forScope() is the live statement it falls back to.
 *
 * @phpstan-type MostActiveRow array{
 *     period: string,
 *     list_rank: int|string,
 *     list_position: int|string,
 *     player_id: string,
 *     player_code: string,
 *     player_name: null|string,
 *     player_country: null|string,
 *     player_avatar: null|string,
 *     puzzles: int|string,
 *     pieces: int|string,
 *     moments: null|string,
 *     period_start: null|string,
 *     computed_at: null|string,
 * }
 */
readonly final class GetMostActivePeople
{
    // Rows per period on the page; "Show all" opens the full list (the directory)
    public const int LIMIT = 5;

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The community_player_stats columns a period and kind ranks by: [results, pieces].
     *
     * @return array{0: string, 1: string}
     */
    public static function columns(CommunityPeriod $period, MostActiveKind $kind): array
    {
        $columns = match ($period) {
            CommunityPeriod::Week => ['solves7d', 'pieces7d'],
            CommunityPeriod::Month => ['solves30d', 'pieces30d'],
            CommunityPeriod::LastMonth => ['solves_last_month', 'pieces_last_month'],
            CommunityPeriod::AllTime => ['solved_total', 'pieces_total'],
        };

        if ($kind === MostActiveKind::Solo) {
            return ['solo_' . $columns[0], 'solo_' . $columns[1]];
        }

        return $columns;
    }

    public function forScope(CommunityScope $scope): MostActivePeople
    {
        return self::hydrate($this->rows($scope, self::LIMIT)['rows']);
    }

    /**
     * The statement: up to `$limit` rows per period, ordered by period and position, and the community stats run they
     * were counted in (`computed_at` of the world's All time facts row - every table of the run carries the same one;
     * null before the first run and when no list has anybody).
     *
     * @return array{computedAt: null|string, rows: list<MostActiveRow>}
     */
    public function rows(CommunityScope $scope, int $limit): array
    {
        $parameters = [];
        $inScope = '';

        if ($scope->country !== null) {
            $inScope = 'AND p.country = :country';
            $parameters['country'] = $scope->country->name;
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('p.id');
        $now = $this->clock->now();
        $lists = [];

        foreach (CommunityPeriod::cases() as $period) {
            [$puzzles, $pieces] = self::columns($period, MostActiveKind::All);
            $moments = 'NULL::text';

            if ($period->showsMoments()) {
                $since = $period->value . 'Since';
                $parameters[$since] = $period->window($now)['start']?->format('Y-m-d H:i:s');
                $moments = <<<SQL
(
        SELECT json_agg(json_build_object(
            'type', pm.type,
            'pieces_count', pm.pieces_count,
            'value', pm.value,
            'occurred_at', pm.occurred_at
        ) ORDER BY pm.occurred_at DESC)::text
        FROM player_moment pm
        WHERE pm.player_id = top.player_id
            AND pm.occurred_at >= :{$since}
    )
SQL;
            }

            // The top rows by a top-N sort, ranked only among themselves: a first row's rank counts the rows above it
            $lists[] = <<<SQL
SELECT
    '{$period->value}' AS period,
    RANK() OVER (ORDER BY top.puzzles DESC, top.pieces DESC) AS list_rank,
    ROW_NUMBER() OVER (ORDER BY top.puzzles DESC, top.pieces DESC, top.last_solved_at DESC NULLS LAST, top.player_id) AS list_position,
    top.player_id,
    top.player_code,
    top.player_name,
    top.player_country,
    top.player_avatar,
    top.puzzles,
    top.pieces,
    {$moments} AS moments,
    -- The window the cron counted the list in (the world's row of community_period_stats): Last month's label
    (SELECT cps.period_start FROM community_period_stats cps WHERE cps.scope = 'world' AND cps.period = '{$period->value}') AS period_start,
    -- The run these numbers come from (CommunityPeopleLists keys its cache entries by it)
    (SELECT cps.computed_at FROM community_period_stats cps WHERE cps.scope = 'world' AND cps.period = 'all_time') AS computed_at
FROM (
    SELECT people.*, people.{$puzzles} AS puzzles, people.{$pieces} AS pieces
    FROM people
    WHERE people.{$puzzles} > 0
    ORDER BY people.{$puzzles} DESC, people.{$pieces} DESC, people.last_solved_at DESC NULLS LAST, people.player_id
    LIMIT {$limit}
) top
SQL;
        }

        $union = implode("\nUNION ALL\n", $lists);

        // The people who can be on a list are read once (one join of the stats with the players)
        $query = <<<SQL
WITH people AS MATERIALIZED (
    SELECT
        p.id AS player_id,
        p.code AS player_code,
        p.name AS player_name,
        p.country AS player_country,
        p.avatar AS player_avatar,
        s.solves7d,
        s.pieces7d,
        s.solves30d,
        s.pieces30d,
        s.solves_last_month,
        s.pieces_last_month,
        s.solved_total,
        s.pieces_total,
        s.last_solved_at
    FROM community_player_stats s
    JOIN player p ON p.id = s.player_id
    WHERE s.solved_total > 0
        AND p.is_private = false
        {$inScope}
        {$notHidden}
)
{$union}
ORDER BY period, list_position
SQL;

        /** @var list<MostActiveRow> $rows */
        $rows = $this->database->executeQuery($query, $parameters)->fetchAllAssociative();

        return [
            'computedAt' => $rows[0]['computed_at'] ?? null,
            'rows' => $rows,
        ];
    }

    /**
     * The lists from rows() as they are shown - their ranks and order already final.
     *
     * @param list<MostActiveRow> $rows
     */
    public static function hydrate(array $rows): MostActivePeople
    {
        $byPeriod = [];
        $periodStarts = [];

        foreach ($rows as $row) {
            $period = $row['period'];

            if ($row['period_start'] !== null) {
                $periodStarts[$period] ??= new DateTimeImmutable($row['period_start']);
            }

            $byPeriod[$period][] = MostActivePerson::fromDatabaseRow([
                'player_id' => $row['player_id'],
                'player_code' => $row['player_code'],
                'player_name' => $row['player_name'],
                'player_country' => $row['player_country'],
                'player_avatar' => $row['player_avatar'],
                'list_rank' => $row['list_rank'],
                'puzzles' => $row['puzzles'],
                'pieces' => $row['pieces'],
                'moments' => $row['moments'],
            ]);
        }

        return new MostActivePeople($byPeriod, $periodStarts);
    }
}
