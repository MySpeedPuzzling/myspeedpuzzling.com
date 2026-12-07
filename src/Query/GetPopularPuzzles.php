<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use SpeedPuzzling\Web\Results\PopularEvent;
use SpeedPuzzling\Web\Value\DatePrecision;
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
 * (GetMostSolvedPuzzles::topInMonth()).
 */
readonly final class GetPopularPuzzles
{
    public const int MIN_PLAYERS = 3;
    public const int EVENT_MIN_PLAYERS = 5;
    public const int RISING_MIN_PLAYERS = 10;
    public const int RISING_MIN_LIFT = 3;
    public const int RISING_BASELINE_DAYS = 28;
    public const int MOST_WANTED_MIN_PLAYERS = 3;
    public const int CATALOGUE_DAYS = 30;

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
     * @return list<array{puzzle_id: string, players: int, results: int, approved_at: null|string}>
     */
    public function ranking(PopularWindow $window, DateTimeImmutable $now, int $limit): array
    {
        $counted = self::sqlCounted('pst');
        $players = self::sqlPlayers('pst');
        $visible = PopularPuzzleVisibility::sqlVisible('p');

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
     * puzzle's players). Ties by the event's id.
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
        $players = self::sqlPlayers('pst');
        $publicEvent = self::sqlPublicEvent();
        $series = PopularEventKind::Series->value;
        $competition = PopularEventKind::Competition->value;

        $query = <<<SQL
WITH via AS MATERIALIZED (
    SELECT
        pst.puzzle_id,
        CASE WHEN cs.id IS NOT NULL THEN '{$series}' ELSE '{$competition}' END AS kind,
        COALESCE(cs.id, c.id) AS event_id,
        {$players} AS players
    FROM puzzle_solving_time pst
    LEFT JOIN competition c ON c.id = pst.competition_id
    LEFT JOIN competition_series cs ON cs.id = COALESCE(c.series_id, pst.competition_series_id)
    WHERE pst.puzzle_id IN (:puzzleIds)
      AND {$counted}
      AND {$publicEvent}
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
     * Rising this week, over every puzzle: players this week >= RISING_MIN_PLAYERS and >= RISING_MIN_LIFT x the weekly
     * average of the RISING_BASELINE_DAYS before the week, smoothed (`players / ((before + 4) / 4.0)`) so nobody before
     * is not an infinite lift. Ordered by lift, then players, then id.
     *
     * @return list<array{puzzle_id: string, players: int, players_before: int, lift: float, puzzle_name: string, manufacturer_id: null|string}>
     */
    public function rising(DateTimeImmutable $now): array
    {
        $counted = self::sqlCounted('pst');
        $countedBefore = self::sqlCounted('before_pst', ':baselineSince');
        $players = self::sqlPlayers('pst');
        $playersBefore = self::sqlPlayers('before_pst');
        $visible = PopularPuzzleVisibility::sqlVisible('p');
        $weeks = self::RISING_BASELINE_DAYS / 7;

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
            'baselineSince' => PopularWindow::Week->since($now)->modify(sprintf('-%d days', self::RISING_BASELINE_DAYS))->format('Y-m-d H:i:s'),
            'now' => $now->format('Y-m-d H:i:s'),
            'minPlayers' => self::RISING_MIN_PLAYERS,
            'minLift' => self::RISING_MIN_LIFT,
        ], [
            'minPlayers' => ParameterType::INTEGER,
            'minLift' => ParameterType::INTEGER,
        ]);

        return $rows;
    }

    /**
     * "At events this week": the public events and series with at least EVENT_MIN_PLAYERS counted players this week
     * (over the puzzles the view may show), by players, the first $eventLimit - each with its first $puzzleLimit puzzles
     * by players. One row per event and puzzle, the events in order, their puzzles in order.
     *
     * @return list<array{kind: string, event_id: string, name: string, shortcut: null|string, slug: null|string, event_players: int, puzzle_id: string, puzzle_players: int}>
     */
    public function eventsThisWeek(DateTimeImmutable $now, int $eventLimit, int $puzzleLimit): array
    {
        $counted = self::sqlCounted('pst');
        $publicEvent = self::sqlPublicEvent();
        $visible = PopularPuzzleVisibility::sqlVisible('p');
        $players = self::sqlPlayers('via');
        $series = PopularEventKind::Series->value;
        $competition = PopularEventKind::Competition->value;

        $query = <<<SQL
WITH via AS MATERIALIZED (
    SELECT
        pst.puzzle_id,
        pst.player_id,
        CASE WHEN cs.id IS NOT NULL THEN '{$series}' ELSE '{$competition}' END AS kind,
        COALESCE(cs.id, c.id) AS event_id
    FROM puzzle_solving_time pst
    LEFT JOIN competition c ON c.id = pst.competition_id
    LEFT JOIN competition_series cs ON cs.id = COALESCE(c.series_id, pst.competition_series_id)
    WHERE {$counted}
      AND {$publicEvent}
),
shown AS MATERIALIZED (
    SELECT via.*
    FROM via
    INNER JOIN puzzle p ON p.id = via.puzzle_id
    WHERE {$visible}
),
events AS (
    SELECT via.kind, via.event_id, {$players} AS players
    FROM shown via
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
    FROM shown via
    INNER JOIN events ON events.kind = via.kind AND events.event_id = via.event_id
    GROUP BY via.kind, via.event_id, via.puzzle_id
)
SELECT
    events.kind,
    events.event_id,
    COALESCE(named_cs.name, named_c.name) AS name,
    COALESCE(named_cs.shortcut, named_c.shortcut) AS shortcut,
    COALESCE(named_cs.slug, named_c.slug) AS slug,
    events.players AS event_players,
    event_puzzles.puzzle_id,
    event_puzzles.players AS puzzle_players
FROM events
INNER JOIN event_puzzles ON event_puzzles.kind = events.kind AND event_puzzles.event_id = events.event_id
LEFT JOIN competition_series named_cs ON events.kind = '{$series}' AND named_cs.id = events.event_id
LEFT JOIN competition named_c ON events.kind = '{$competition}' AND named_c.id = events.event_id
WHERE event_puzzles.position <= :puzzleLimit
ORDER BY events.players DESC, events.event_id, event_puzzles.position
SQL;

        /** @var list<array{kind: string, event_id: string, name: string, shortcut: null|string, slug: null|string, event_players: int, puzzle_id: string, puzzle_players: int}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'since' => PopularWindow::Week->since($now)->format('Y-m-d H:i:s'),
            'now' => $now->format('Y-m-d H:i:s'),
            'minPlayers' => self::EVENT_MIN_PLAYERS,
            'eventLimit' => $eventLimit,
            'puzzleLimit' => $puzzleLimit,
        ], [
            'minPlayers' => ParameterType::INTEGER,
            'eventLimit' => ParameterType::INTEGER,
            'puzzleLimit' => ParameterType::INTEGER,
        ]);

        return $rows;
    }

    /**
     * New in the catalogue: approved (COALESCE(approved_at, added_at)) in the last CATALOGUE_DAYS and solved by at least
     * one player in them (the counting rule), by players, then the newest, then id.
     *
     * @return list<array{puzzle_id: string, players: int}>
     */
    public function newInCatalogue(DateTimeImmutable $now, int $limit): array
    {
        $counted = self::sqlCounted('pst');
        $players = self::sqlPlayers('pst');
        $visible = PopularPuzzleVisibility::sqlVisible('p');

        $query = <<<SQL
WITH counted AS MATERIALIZED (
    SELECT pst.puzzle_id, {$players} AS players
    FROM puzzle_solving_time pst
    WHERE {$counted}
    GROUP BY pst.puzzle_id
)
SELECT counted.puzzle_id, counted.players
FROM counted
INNER JOIN puzzle p ON p.id = counted.puzzle_id
WHERE COALESCE(p.approved_at, p.added_at) >= :since::timestamp
  AND {$visible}
ORDER BY counted.players DESC, COALESCE(p.approved_at, p.added_at) DESC, counted.puzzle_id
LIMIT :limit
SQL;

        /** @var list<array{puzzle_id: string, players: int}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'since' => $now->modify(sprintf('-%d days', self::CATALOGUE_DAYS))->format('Y-m-d H:i:s'),
            'now' => $now->format('Y-m-d H:i:s'),
            'limit' => $limit,
        ], [
            'limit' => ParameterType::INTEGER,
        ]);

        return $rows;
    }

    /**
     * Most wanted: distinct players who added the puzzle to their wishlist in the last CATALOGUE_DAYS, at least
     * MOST_WANTED_MIN_PLAYERS, by that count, then id.
     *
     * @return list<array{puzzle_id: string, players: int}>
     */
    public function mostWanted(DateTimeImmutable $now, int $limit): array
    {
        $visible = PopularPuzzleVisibility::sqlVisible('p');

        $query = <<<SQL
WITH wanted AS MATERIALIZED (
    SELECT wli.puzzle_id, COUNT(DISTINCT wli.player_id) AS players
    FROM wish_list_item wli
    WHERE wli.added_at >= :since::timestamp
      AND wli.added_at <= :now::timestamp
    GROUP BY wli.puzzle_id
    HAVING COUNT(DISTINCT wli.player_id) >= :minPlayers
)
SELECT wanted.puzzle_id, wanted.players
FROM wanted
INNER JOIN puzzle p ON p.id = wanted.puzzle_id
WHERE {$visible}
ORDER BY wanted.players DESC, wanted.puzzle_id
LIMIT :limit
SQL;

        /** @var list<array{puzzle_id: string, players: int}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'since' => $now->modify(sprintf('-%d days', self::CATALOGUE_DAYS))->format('Y-m-d H:i:s'),
            'now' => $now->format('Y-m-d H:i:s'),
            'minPlayers' => self::MOST_WANTED_MIN_PLAYERS,
            'limit' => $limit,
        ], [
            'minPlayers' => ParameterType::INTEGER,
            'limit' => ParameterType::INTEGER,
        ]);

        return $rows;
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
     * @param array{kind: string, event_id: string, name: string, shortcut: null|string, slug: null|string, ...} $row
     */
    public static function eventFromRow(array $row): PopularEvent
    {
        return new PopularEvent(
            kind: PopularEventKind::from($row['kind']),
            id: $row['event_id'],
            name: $row['name'],
            shortcut: $row['shortcut'],
            slug: $row['slug'],
        );
    }
}
