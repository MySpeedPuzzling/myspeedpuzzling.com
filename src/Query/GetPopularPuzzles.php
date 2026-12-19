<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use SpeedPuzzling\Web\Results\PopularEvent;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\EventLogo;
use SpeedPuzzling\Web\Value\PopularEventKind;
use SpeedPuzzling\Web\Value\PopularWindow;

/**
 * The statements behind the puzzle database's "popular now" view (docs/features/puzzle-overview/popular-puzzles.md),
 * run by the refresh every 10 minutes (PopularPuzzles), never per request.
 *
 * A result counts when it is finished (CountsAsSolve), not suspicious, **entered** in the window (`tracked_at >= since`)
 * **and solved** in it (`COALESCE(finished_at, tracked_at) >= date_trunc('day', since)` - a finish date entered as a day
 * compares as a date; a result known only to its month or year never): a late entry of an old solve must not make a
 * puzzle look popular now. A puzzle scores its
 * distinct players - an imported result without a player (player_id NULL) counts as one each. Team members are not
 * counted, the tracker is. Every statement leaves out what PopularPuzzleVisibility::sqlVisible() hides, and names
 * events only through IsCompetitionPubliclyVisible / IsSeriesPubliclyVisible; a series pick belongs to its series
 * (`COALESCE(c.series_id, pst.competition_series_id)`).
 *
 * Counted per puzzle first in a MATERIALIZED CTE over the tracked_at index, the puzzle joined for the top rows only
 * (the pattern of Home's former Most solved puzzles, removed in docs/features/home-feed/phase-1-community.md).
 */
readonly final class GetPopularPuzzles
{
    public const int MIN_PLAYERS = 3;
    public const int EVENT_MIN_PLAYERS = 5;
    public const int EVENT_PUZZLE_MIN_PLAYERS = 2;
    public const int TRENDING_MIN_PLAYERS = 10;
    public const int TRENDING_MIN_LIFT = 3;
    public const int TRENDING_BASELINE_DAYS = 28;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The distinct players of the rows grouped, an imported result without a player counting as one
     */
    private static function sqlPlayers(string $alias): string
    {
        return "(COUNT(DISTINCT {$alias}.player_id) + COUNT(*) FILTER (WHERE {$alias}.player_id IS NULL))";
    }

    /**
     * A counted result of the window starting at $sinceParameter (and ending at :now): finished, not suspicious, entered
     * and solved in the window. A result known only to its month or year (an imported spreadsheet row - finished_at is
     * the first day of the period, DatePrecision) is not known to be solved in the window: left out.
     */
    private static function sqlCounted(string $alias, string $sinceParameter = ':since'): string
    {
        $countsAsSolve = CountsAsSolve::condition($alias);
        $exactDay = DatePrecision::sqlExactDay($alias);

        return "{$alias}.tracked_at >= {$sinceParameter}::timestamp"
            . " AND {$alias}.tracked_at <= :now::timestamp"
            . " AND COALESCE({$alias}.finished_at, {$alias}.tracked_at) >= date_trunc('day', {$sinceParameter}::timestamp)"
            . " AND {$exactDay}"
            . " AND {$alias}.suspicious = false"
            . " AND {$countsAsSolve}";
    }

    /**
     * The ranking of a window: puzzles with at least MIN_PLAYERS players, by players, then results, then id (stable
     * pages), the first $limit. `approved_at` = COALESCE(approved_at, added_at) - the "New" chip.
     *
     * The previous window (the movement): the same statement with $now = the window's start - counted as it was then
     * (entered and solved in that window), shown under the visibility rule of $visibleAt (today: a puzzle secret now is
     * left out of it too).
     *
     * @return list<array{puzzle_id: string, players: int, results: int, approved_at: null|string}>
     */
    public function ranking(PopularWindow $window, DateTimeImmutable $now, int $limit, null|DateTimeImmutable $visibleAt = null): array
    {
        $counted = self::sqlCounted('pst');
        $players = self::sqlPlayers('pst');
        $visible = PopularPuzzleVisibility::sqlVisible('p', ':visibleAt');

        $query = <<<SQL
WITH counted AS MATERIALIZED (
    SELECT
        pst.puzzle_id,
        {$players} AS players,
        COUNT(*) AS results
    FROM puzzle_solving_time pst
    WHERE {$counted}
    GROUP BY pst.puzzle_id
    HAVING {$players} >= :minPlayers
)
SELECT
    counted.puzzle_id,
    counted.players,
    counted.results,
    COALESCE(p.approved_at, p.added_at) AS approved_at
FROM counted
INNER JOIN puzzle p ON p.id = counted.puzzle_id
WHERE {$visible}
ORDER BY counted.players DESC, counted.results DESC, counted.puzzle_id
LIMIT :limit
SQL;

        /** @var list<array{puzzle_id: string, players: int, results: int, approved_at: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'since' => $window->since($now)->format('Y-m-d H:i:s'),
            'now' => $now->format('Y-m-d H:i:s'),
            'visibleAt' => ($visibleAt ?? $now)->format('Y-m-d H:i:s'),
            'minPlayers' => self::MIN_PLAYERS,
            'limit' => $limit,
        ], [
            'minPlayers' => ParameterType::INTEGER,
            'limit' => ParameterType::INTEGER,
        ]);

        return $rows;
    }

    /**
     * Per puzzle the public event or series most of its players of the window came through, with at least
     * EVENT_MIN_PLAYERS of them (the "at least a third of the puzzle's players" part is the caller's - it knows the
     * puzzle's players). Ties by the event's id. Only results of an event that took place in the window count
     * (sqlTookPlaceInWindow()) - a past event logged now names no chip.
     *
     * @param list<string> $puzzleIds
     * @return array<string, array{event: PopularEvent, players: int}>
     */
    public function eventsOfPuzzles(array $puzzleIds, PopularWindow $window, DateTimeImmutable $now): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        $counted = self::sqlCounted('pst');
        $players = self::sqlPlayers('event_rows');
        $publicEvent = self::sqlPublicEvent();
        $series = PopularEventKind::Series->value;
        $competition = PopularEventKind::Competition->value;
        $tookPlace = self::sqlTookPlaceInWindow();

        $query = <<<SQL
WITH counted_rows AS MATERIALIZED (
    SELECT
        pst.puzzle_id,
        pst.player_id,
        CASE WHEN cs.id IS NOT NULL THEN '{$series}' ELSE '{$competition}' END AS kind,
        COALESCE(cs.id, c.id) AS event_id,
        pst.competition_id
    FROM puzzle_solving_time pst
    LEFT JOIN competition c ON c.id = pst.competition_id
    LEFT JOIN competition_series cs ON cs.id = COALESCE(c.series_id, pst.competition_series_id)
    WHERE pst.puzzle_id IN (:puzzleIds)
      AND {$counted}
      AND {$publicEvent}
),
{$tookPlace},
via AS MATERIALIZED (
    SELECT event_rows.puzzle_id, event_rows.kind, event_rows.event_id, {$players} AS players
    FROM event_rows
    GROUP BY 1, 2, 3
    HAVING {$players} >= :minPlayers
),
best AS (
    SELECT DISTINCT ON (via.puzzle_id) via.puzzle_id, via.kind, via.event_id, via.players
    FROM via
    ORDER BY via.puzzle_id, via.players DESC, via.event_id
)
SELECT
    best.puzzle_id,
    best.kind,
    best.event_id,
    best.players,
    COALESCE(named_cs.name, named_c.name) AS name,
    COALESCE(named_cs.shortcut, named_c.shortcut) AS shortcut,
    COALESCE(named_cs.slug, named_c.slug) AS slug
FROM best
LEFT JOIN competition_series named_cs ON best.kind = '{$series}' AND named_cs.id = best.event_id
LEFT JOIN competition named_c ON best.kind = '{$competition}' AND named_c.id = best.event_id
SQL;

        $rows = $this->database->fetchAllAssociative($query, [
            'puzzleIds' => $puzzleIds,
            'since' => $window->since($now)->format('Y-m-d H:i:s'),
            'now' => $now->format('Y-m-d H:i:s'),
            'minPlayers' => self::EVENT_MIN_PLAYERS,
        ], [
            'puzzleIds' => ArrayParameterType::STRING,
            'minPlayers' => ParameterType::INTEGER,
        ]);

        $events = [];

        foreach ($rows as $row) {
            /** @var array{puzzle_id: string, kind: string, event_id: string, players: int, name: string, shortcut: null|string, slug: null|string} $row */
            $events[$row['puzzle_id']] = [
                'event' => self::eventFromRow($row),
                'players' => $row['players'],
            ];
        }

        return $events;
    }

    /**
     * Trending this week, over every puzzle: players this week >= TRENDING_MIN_PLAYERS and >= TRENDING_MIN_LIFT x the weekly
     * average of the TRENDING_BASELINE_DAYS before the week, smoothed (`players / ((before + 4) / 4.0)`) so nobody before
     * is not an infinite lift. Ordered by lift, then players, then id.
     *
     * @return list<array{puzzle_id: string, players: int, players_before: int, lift: float, puzzle_name: string, manufacturer_id: null|string}>
     */
    public function trending(DateTimeImmutable $now): array
    {
        $counted = self::sqlCounted('pst');
        $countedBefore = self::sqlCounted('before_pst', ':baselineSince');
        $players = self::sqlPlayers('pst');
        $playersBefore = self::sqlPlayers('before_pst');
        $visible = PopularPuzzleVisibility::sqlVisible('p');
        $weeks = self::TRENDING_BASELINE_DAYS / 7;

        $query = <<<SQL
WITH this_week AS MATERIALIZED (
    SELECT pst.puzzle_id, {$players} AS players
    FROM puzzle_solving_time pst
    WHERE {$counted}
    GROUP BY pst.puzzle_id
    HAVING {$players} >= :minPlayers
),
before AS MATERIALIZED (
    SELECT before_pst.puzzle_id, {$playersBefore} AS players
    FROM puzzle_solving_time before_pst
    WHERE before_pst.puzzle_id IN (SELECT this_week.puzzle_id FROM this_week)
      AND {$countedBefore}
      AND before_pst.tracked_at < :since::timestamp
    GROUP BY before_pst.puzzle_id
),
lifted AS (
    SELECT
        this_week.puzzle_id,
        this_week.players,
        COALESCE(before.players, 0) AS players_before,
        this_week.players / ((COALESCE(before.players, 0) + {$weeks}) / {$weeks}.0) AS lift
    FROM this_week
    LEFT JOIN before ON before.puzzle_id = this_week.puzzle_id
)
SELECT
    lifted.puzzle_id,
    lifted.players,
    lifted.players_before,
    lifted.lift::float AS lift,
    p.name AS puzzle_name,
    p.manufacturer_id
FROM lifted
INNER JOIN puzzle p ON p.id = lifted.puzzle_id
WHERE lifted.lift >= :minLift
  AND {$visible}
ORDER BY lifted.lift DESC, lifted.players DESC, lifted.puzzle_id
SQL;

        /** @var list<array{puzzle_id: string, players: int, players_before: int, lift: float, puzzle_name: string, manufacturer_id: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'since' => PopularWindow::Week->since($now)->format('Y-m-d H:i:s'),
            'baselineSince' => PopularWindow::Week->since($now)->modify(sprintf('-%d days', self::TRENDING_BASELINE_DAYS))->format('Y-m-d H:i:s'),
            'now' => $now->format('Y-m-d H:i:s'),
            'minPlayers' => self::TRENDING_MIN_PLAYERS,
            'minLift' => self::TRENDING_MIN_LIFT,
        ], [
            'minPlayers' => ParameterType::INTEGER,
            'minLift' => ParameterType::INTEGER,
        ]);

        return $rows;
    }

    /**
     * "At events this week": the public events and series that took place this week (sqlTookPlaceInWindow()) with the
     * puzzles they used - a puzzle with at least EVENT_PUZZLE_MIN_PLAYERS counted players there, the event with at least
     * EVENT_MIN_PLAYERS over those puzzles (over the puzzles the view may show), by players, the first $eventLimit - each
     * with its first $puzzleLimit puzzles by players. One row per event and puzzle, the events in order, their puzzles in
     * order. With the card's logo, online, location and - a one-time event only - its first day.
     *
     * @return list<array{kind: string, event_id: string, name: string, shortcut: null|string, slug: null|string, logo: null|string, is_online: bool, location: null|string, date_from: null|string, event_players: int, puzzle_id: string, puzzle_players: int}>
     */
    public function eventsThisWeek(DateTimeImmutable $now, int $eventLimit, int $puzzleLimit): array
    {
        $counted = self::sqlCounted('pst');
        $publicEvent = self::sqlPublicEvent();
        $tookPlace = self::sqlTookPlaceInWindow();
        $visible = PopularPuzzleVisibility::sqlVisible('p');
        $players = self::sqlPlayers('via');
        $series = PopularEventKind::Series->value;
        $competition = PopularEventKind::Competition->value;
        // The card's logo (EventLogo): a series' own or its organization's, a one-time event's own or its organization's -
        // one of named_c / named_cs is set; the strips are the same for everybody, so only a publicly visible organization
        $logo = EventLogo::sql('named_c', 'named_cs', 'logo_o');
        $logoOrganization = EventLogo::sqlJoinOrganization('logo_o', 'named_c', 'named_cs');

        $query = <<<SQL
WITH counted_rows AS MATERIALIZED (
    SELECT
        pst.puzzle_id,
        pst.player_id,
        CASE WHEN cs.id IS NOT NULL THEN '{$series}' ELSE '{$competition}' END AS kind,
        COALESCE(cs.id, c.id) AS event_id,
        pst.competition_id
    FROM puzzle_solving_time pst
    LEFT JOIN competition c ON c.id = pst.competition_id
    LEFT JOIN competition_series cs ON cs.id = COALESCE(c.series_id, pst.competition_series_id)
    WHERE {$counted}
      AND {$publicEvent}
),
{$tookPlace},
shown AS MATERIALIZED (
    SELECT event_rows.*
    FROM event_rows
    INNER JOIN puzzle p ON p.id = event_rows.puzzle_id
    WHERE {$visible}
),
used_puzzles AS (
    SELECT via.kind, via.event_id, via.puzzle_id
    FROM shown via
    GROUP BY via.kind, via.event_id, via.puzzle_id
    HAVING {$players} >= :minPuzzlePlayers
),
kept AS MATERIALIZED (
    SELECT shown.*
    FROM shown
    INNER JOIN used_puzzles ON used_puzzles.kind = shown.kind
        AND used_puzzles.event_id = shown.event_id
        AND used_puzzles.puzzle_id = shown.puzzle_id
),
events AS (
    SELECT via.kind, via.event_id, {$players} AS players
    FROM kept via
    GROUP BY via.kind, via.event_id
    HAVING {$players} >= :minPlayers
    ORDER BY players DESC, via.event_id
    LIMIT :eventLimit
),
event_puzzles AS (
    SELECT
        via.kind,
        via.event_id,
        via.puzzle_id,
        {$players} AS players,
        ROW_NUMBER() OVER (PARTITION BY via.kind, via.event_id ORDER BY {$players} DESC, via.puzzle_id) AS position
    FROM kept via
    INNER JOIN events ON events.kind = via.kind AND events.event_id = via.event_id
    GROUP BY via.kind, via.event_id, via.puzzle_id
)
SELECT
    events.kind,
    events.event_id,
    COALESCE(named_cs.name, named_c.name) AS name,
    COALESCE(named_cs.shortcut, named_c.shortcut) AS shortcut,
    COALESCE(named_cs.slug, named_c.slug) AS slug,
    {$logo} AS logo,
    COALESCE(named_cs.is_online, named_c.is_online) AS is_online,
    COALESCE(named_cs.location, named_c.location) AS location,
    named_c.date_from,
    events.players AS event_players,
    event_puzzles.puzzle_id,
    event_puzzles.players AS puzzle_players
FROM events
INNER JOIN event_puzzles ON event_puzzles.kind = events.kind AND event_puzzles.event_id = events.event_id
LEFT JOIN competition_series named_cs ON events.kind = '{$series}' AND named_cs.id = events.event_id
LEFT JOIN competition named_c ON events.kind = '{$competition}' AND named_c.id = events.event_id
{$logoOrganization}
WHERE event_puzzles.position <= :puzzleLimit
ORDER BY events.players DESC, events.event_id, event_puzzles.position
SQL;

        /** @var list<array{kind: string, event_id: string, name: string, shortcut: null|string, slug: null|string, logo: null|string, is_online: bool, location: null|string, date_from: null|string, event_players: int, puzzle_id: string, puzzle_players: int}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'since' => PopularWindow::Week->since($now)->format('Y-m-d H:i:s'),
            'now' => $now->format('Y-m-d H:i:s'),
            'minPlayers' => self::EVENT_MIN_PLAYERS,
            'minPuzzlePlayers' => self::EVENT_PUZZLE_MIN_PLAYERS,
            'eventLimit' => $eventLimit,
            'puzzleLimit' => $puzzleLimit,
        ], [
            'minPlayers' => ParameterType::INTEGER,
            'minPuzzlePlayers' => ParameterType::INTEGER,
            'eventLimit' => ParameterType::INTEGER,
            'puzzleLimit' => ParameterType::INTEGER,
        ]);

        return $rows;
    }

    /**
     * Which counted results of an event belong to the window: the event took place in it (docs/features/puzzle-overview/
     * popular-puzzles.md "Events that took place in the window"), so a past event logged now - late entries left at
     * today's date, new players backfilling a championship of last year - never shows as this week's.
     *
     * Needs a CTE `counted_rows` (puzzle_id, player_id, kind, event_id, competition_id = the time's competition: the
     * explicit link or a series pick's matched edition; NULL for a series-level pick) and the parameters :since/:now of
     * the window. Defines `event_rows` (puzzle_id, player_id, kind, event_id), the rows that took place:
     *
     * 1. The competition has a day span (its dates and its rounds' local days, SeriesEditionMatch's span) - the row
     *    counts only when the span, widened by one day each side, overlaps the window's days.
     * 2. No span (an undated listing without rounds, a series-level pick) - the puzzle counts for that event only when
     *    more players solved it there (undated rows) in the window than before it (solved before the window's first
     *    day, undated rows of the same event too): a puzzle the event used weeks ago does not come back with a late
     *    entry.
     */
    private static function sqlTookPlaceInWindow(): string
    {
        $roundDay = SeriesEditionMatch::sqlRoundLocalDay('cr');
        $countsAsSolve = CountsAsSolve::condition('earlier');
        $playersInWindow = self::sqlPlayers('spanned_rows');
        $playersEarlier = self::sqlPlayers('earlier');
        $series = PopularEventKind::Series->value;
        $competition = PopularEventKind::Competition->value;

        return <<<SQL
event_span AS MATERIALIZED (
    SELECT
        c.id AS competition_id,
        LEAST(CAST(COALESCE(c.date_from, c.date_to) AS DATE), rd.first_day) AS span_from,
        GREATEST(CAST(COALESCE(c.date_to, c.date_from) AS DATE), rd.last_day) AS span_to
    FROM competition c
    LEFT JOIN LATERAL (
        SELECT MIN({$roundDay}) AS first_day, MAX({$roundDay}) AS last_day
        FROM competition_round cr
        WHERE cr.competition_id = c.id
    ) rd ON true
    WHERE c.id IN (SELECT counted_rows.competition_id FROM counted_rows)
),
spanned_rows AS MATERIALIZED (
    SELECT
        counted_rows.*,
        event_span.span_from IS NOT NULL AS dated,
        COALESCE(
            event_span.span_to >= CAST(:since::timestamp AS DATE) - 1
                AND event_span.span_from <= CAST(:now::timestamp AS DATE) + 1,
            false
        ) AS in_window
    FROM counted_rows
    LEFT JOIN event_span ON event_span.competition_id = counted_rows.competition_id
),
undated_pairs AS MATERIALIZED (
    SELECT spanned_rows.kind, spanned_rows.event_id, spanned_rows.puzzle_id, {$playersInWindow} AS players
    FROM spanned_rows
    WHERE spanned_rows.dated = false
    GROUP BY 1, 2, 3
),
undated_earlier AS MATERIALIZED (
    -- Like against like: players of the same event's undated rows (a series-level pick, an event without dates or
    -- rounds) before the window - a dated edition's results are judged by its own days, never here
    SELECT undated_pairs.kind, undated_pairs.event_id, undated_pairs.puzzle_id, {$playersEarlier} AS players
    FROM undated_pairs
    INNER JOIN puzzle_solving_time earlier ON earlier.puzzle_id = undated_pairs.puzzle_id
    LEFT JOIN competition earlier_c ON earlier_c.id = earlier.competition_id
    WHERE COALESCE(earlier_c.series_id, earlier.competition_series_id, earlier.competition_id) = undated_pairs.event_id
      AND (CASE WHEN COALESCE(earlier_c.series_id, earlier.competition_series_id) IS NOT NULL THEN '{$series}' ELSE '{$competition}' END) = undated_pairs.kind
      AND (
          earlier.competition_id IS NULL
          OR (
              earlier_c.date_from IS NULL AND earlier_c.date_to IS NULL
              AND NOT EXISTS (SELECT 1 FROM competition_round earlier_cr WHERE earlier_cr.competition_id = earlier_c.id)
          )
      )
      AND COALESCE(earlier.finished_at, earlier.tracked_at) < date_trunc('day', :since::timestamp)
      AND earlier.suspicious = false
      AND {$countsAsSolve}
    GROUP BY 1, 2, 3
),
event_rows AS MATERIALIZED (
    SELECT spanned_rows.puzzle_id, spanned_rows.player_id, spanned_rows.kind, spanned_rows.event_id
    FROM spanned_rows
    LEFT JOIN undated_pairs ON undated_pairs.kind = spanned_rows.kind
        AND undated_pairs.event_id = spanned_rows.event_id
        AND undated_pairs.puzzle_id = spanned_rows.puzzle_id
    LEFT JOIN undated_earlier ON undated_earlier.kind = spanned_rows.kind
        AND undated_earlier.event_id = spanned_rows.event_id
        AND undated_earlier.puzzle_id = spanned_rows.puzzle_id
    WHERE CASE
        WHEN spanned_rows.dated THEN spanned_rows.in_window
        ELSE undated_pairs.players > COALESCE(undated_earlier.players, 0)
    END
)
SQL;
    }

    /**
     * A result linked to an event (`competition_id`) or a series (a series pick, `competition_series_id`) - each public:
     * the event by IsCompetitionPubliclyVisible (a draft edition of a public series counts nothing), a series by
     * IsSeriesPubliclyVisible. Aliases: `pst`, `c` = its competition, `cs` = its series
     * (`COALESCE(c.series_id, pst.competition_series_id)`).
     */
    private static function sqlPublicEvent(): string
    {
        $competitionVisible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $seriesVisible = IsSeriesPubliclyVisible::SQL_CONDITION;

        return "(pst.competition_id IS NOT NULL OR pst.competition_series_id IS NOT NULL)"
            . " AND (c.id IS NULL OR {$competitionVisible})"
            . " AND (cs.id IS NULL OR {$seriesVisible})";
    }

    /**
     * @param array{kind: string, event_id: string, name: string, shortcut: null|string, slug: null|string, logo?: null|string, is_online?: bool, location?: null|string, date_from?: null|string, ...} $row
     */
    public static function eventFromRow(array $row): PopularEvent
    {
        $dateFrom = $row['date_from'] ?? null;

        return new PopularEvent(
            kind: PopularEventKind::from($row['kind']),
            id: $row['event_id'],
            name: $row['name'],
            shortcut: $row['shortcut'],
            slug: $row['slug'],
            logo: $row['logo'] ?? null,
            isOnline: (bool) ($row['is_online'] ?? false),
            location: ($row['location'] ?? null) === '' ? null : ($row['location'] ?? null),
            dateFrom: $dateFrom === null ? null : new DateTimeImmutable($dateFrom),
        );
    }
}
