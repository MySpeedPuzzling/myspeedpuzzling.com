<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Services\ActivityCalendarStreakCalculator;
use SpeedPuzzling\Web\Services\Puzzled\RecapFacts;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\Puzzled\MosaicOrder;
use SpeedPuzzling\Web\Value\PuzzledTier;

/**
 * The raw facts of a player's year for "Puzzled" (docs/features/puzzled-2026.md), stored as the payload of
 * player_year_recap: ids and numbers only - never a name, nothing that depends on who looks (blocks, private players,
 * event visibility are resolved at read time by GetYearRecap), never custom values, the player's time zone, photos of
 * their copies or members-only numbers. A fact without data is left out, never stored empty.
 *
 * The player's results are YearRecapPersonResults::sqlOfPlayer() - own and registered-member pair/team results, no
 * suspicious time, no secret puzzle; an unfinished result adds its pieces but is not a solve. Day facts (active days,
 * the streak) are the profile calendar's (GetPlayerActivityCalendar::activeDaysInYear(), ActivityCalendarStreakCalculator),
 * so the story never disagrees with it. A result known only to its month or year has no day: it is never the first or
 * last puzzle of the year, and one known only to its year has no month either.
 *
 * Payload keys (all but `version`, `year`, `tier` and `counts.solves` optional): see docs/features/puzzled-2026.md.
 *
 * @phpstan-type RecapRow array{time_id: string, puzzle_id: string, manufacturer_id: null|string, pieces_count: int, solved_on: string, tracked_at: string, exact_day: bool, finished_at_precision: null|string, is_solve: bool, pieces_puzzled: int, seconds_puzzled: null|int, first_attempt: bool, competition_id: null|string, imported: bool, team: null|string, picture_hidden: bool}
 */
readonly final class GetYearRecapFacts
{
    private const int COVERS = 12;
    private const int CO_PUZZLERS = 10;
    private const int THEMES = 6;
    private const int SPEED_PIECES = 500;
    private const int COLOUR_CHIPS = 3;

    /** At most this many puzzles of a year are kept for the colour mosaic (it draws at most MosaicOrder::MAX_TILES) */
    private const int MOSAIC_STORED = 1200;

    /** Palette families that are no colour of a stripe (puzzle-vision `colors`: family()) */
    private const array NOT_A_COLOUR = ['grey', 'black', 'white'];

    /** puzzle_tag facets a sticker can be made of */
    private const array THEME_FACETS = ['theme', 'season', 'holiday', 'scene'];

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private GetPlayerActivityCalendar $activityCalendar,
        private ActivityCalendarStreakCalculator $streakCalculator,
    ) {
    }

    /**
     * @return array<string, mixed>
     * @throws PlayerNotFound
     */
    public function forPlayer(string $playerId, int $year): array
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $playerId = strtolower($playerId);

        /** @var false|array{streak_opted_out: bool} $player */
        $player = $this->database
            ->executeQuery('SELECT player.streak_opted_out FROM player WHERE player.id = :playerId', ['playerId' => $playerId])
            ->fetchAssociative();

        if ($player === false) {
            throw new PlayerNotFound();
        }

        $parameters = [
            'playerId' => $playerId,
            'yearStart' => sprintf('%04d-01-01 00:00:00', $year),
            'yearEnd' => sprintf('%04d-01-01 00:00:00', $year + 1),
            'now' => $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];

        $rows = $this->rows($parameters);
        $solves = array_values(array_filter($rows, static fn (array $row): bool => $row['is_solve']));
        $solveCount = count($solves);

        // Active days and the streak are the profile calendar's own (finished_at, unfinished results count, secret
        // puzzles NOT left out) on purpose: the story must never disagree with the calendar on the same profile, and
        // both are the owner's alone - a count of days, no puzzle - so a secret puzzle's day reveals nothing to anybody
        $activeDays = $this->activityCalendar->activeDaysInYear($playerId, $year);

        $payload = [
            'version' => RecapFacts::VERSION,
            'year' => $year,
            'tier' => PuzzledTier::fromSolves($solveCount)->value,
            'counts' => $this->counts($rows, $solves, count($activeDays)),
        ];

        if ($solves !== []) {
            $payload += $this->months($solves);
            $payload['covers'] = $this->covers($solves);
            $payload += $this->firstAndLast($solves);
            $payload['biggest'] = $this->biggest($solves);
            $payload['coPuzzlers'] = $this->coPuzzlers($solves, $playerId);
            $payload['colours'] = $this->colours($solves);
            $payload['themes'] = $this->themes($solves, $parameters['now']);
        }

        $payload['events'] = $this->events($rows);
        $payload['speed'] = $this->speed($parameters);

        if ($player['streak_opted_out'] === false) {
            $payload['streak'] = $this->streak($activeDays);
        }

        if ($solveCount >= PuzzledTier::FULL_FROM_SOLVES) {
            $payload['habits'] = $this->habits($parameters);
            $payload['habitCounts'] = $this->habitCounts($parameters);
        }

        return array_filter($payload, static fn (mixed $fact): bool => $fact !== null && $fact !== []);
    }

    /**
     * @param array{playerId: string, yearStart: string, yearEnd: string, now: string} $parameters
     * @return list<RecapRow>
     */
    private function rows(array $parameters): array
    {
        $personResults = YearRecapPersonResults::sqlOfPlayer();

        $query = <<<SQL
WITH person_results AS (
{$personResults}
)
SELECT
    r.time_id,
    r.puzzle_id,
    r.manufacturer_id,
    r.pieces_count,
    r.solved_on,
    r.tracked_at,
    r.exact_day,
    r.finished_at_precision,
    r.is_solve,
    r.pieces_puzzled,
    r.seconds_puzzled,
    r.first_attempt,
    r.competition_id,
    r.imported,
    r.team,
    (p.hide_image_until IS NOT NULL AND p.hide_image_until > :now) AS picture_hidden
FROM person_results r
INNER JOIN puzzle p ON p.id = r.puzzle_id
ORDER BY r.solved_on, r.tracked_at, r.time_id
SQL;

        /** @var list<RecapRow> $rows */
        $rows = $this->database->executeQuery($query, $parameters)->fetchAllAssociative();

        return $rows;
    }

    /**
     * @param list<RecapRow> $rows
     * @param list<RecapRow> $solves
     * @return array<string, int>
     */
    private function counts(array $rows, array $solves, int $activeDays): array
    {
        $counts = [
            'solves' => count($solves),
            'pieces' => array_sum(array_column($rows, 'pieces_puzzled')),
            // An imported event result is a solve, never a time of the player's (the organiser's sheet's clock)
            'seconds' => array_sum(array_map(static fn (array $row): int => $row['imported'] ? 0 : $row['seconds_puzzled'] ?? 0, $rows)),
            'distinctPuzzles' => count(array_unique(array_column($solves, 'puzzle_id'))),
            'brands' => count(array_unique(array_filter(array_column($solves, 'manufacturer_id')))),
            'activeDays' => $activeDays,
            'firstTries' => count(array_filter($solves, static fn (array $row): bool => $row['first_attempt'])),
        ];

        // The number of solves is always there (tier, the community percentile); other zeros are no fact
        return array_filter($counts, static fn (int $count, string $key): bool => $key === 'solves' || $count > 0, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param non-empty-list<RecapRow> $solves
     * @return array{months?: list<int>, bestMonth?: int}
     */
    private function months(array $solves): array
    {
        /** @var non-empty-list<int> $months */
        $months = array_fill(0, 12, 0);

        foreach ($solves as $solve) {
            // A result known only to its year has no month (its stored January 1st is invented)
            if ($solve['finished_at_precision'] === 'year') {
                continue;
            }

            $months[(int) substr($solve['solved_on'], 5, 2) - 1]++;
        }

        if (max($months) === 0) {
            return [];
        }

        return [
            'months' => array_values($months),
            'bestMonth' => (int) array_search(max($months), $months, true) + 1,
        ];
    }

    /**
     * Up to 12 distinct puzzles: the most solved first, then the most recent.
     *
     * @param non-empty-list<RecapRow> $solves
     * @return list<string>
     */
    private function covers(array $solves): array
    {
        /** @var array<string, array{count: int, last: string}> $puzzles */
        $puzzles = [];

        foreach ($solves as $solve) {
            $puzzleId = $solve['puzzle_id'];
            $puzzles[$puzzleId] = [
                'count' => ($puzzles[$puzzleId]['count'] ?? 0) + 1,
                'last' => max($puzzles[$puzzleId]['last'] ?? '', $solve['solved_on']),
            ];
        }

        uksort($puzzles, static fn (string $a, string $b): int => [$puzzles[$b]['count'], $puzzles[$b]['last'], $a] <=> [$puzzles[$a]['count'], $puzzles[$a]['last'], $b]);

        return array_slice(array_map(strval(...), array_keys($puzzles)), 0, self::COVERS);
    }

    /**
     * The first and the last solve of the year that know their day (rows come ordered by day, logging moment, id).
     *
     * @param non-empty-list<RecapRow> $solves
     * @return array{first?: array{puzzleId: string, date: string}, last?: array{puzzleId: string, date: string}}
     */
    private function firstAndLast(array $solves): array
    {
        $exact = array_values(array_filter($solves, static fn (array $solve): bool => $solve['exact_day']));

        if ($exact === []) {
            return [];
        }

        $first = $exact[0];
        $last = $exact[count($exact) - 1];

        return [
            'first' => ['puzzleId' => $first['puzzle_id'], 'date' => substr($first['solved_on'], 0, 10)],
            'last' => ['puzzleId' => $last['puzzle_id'], 'date' => substr($last['solved_on'], 0, 10)],
        ];
    }

    /**
     * @param non-empty-list<RecapRow> $solves
     * @return array{puzzleId: string, pieces: int}
     */
    private function biggest(array $solves): array
    {
        $biggest = $solves[0];

        foreach ($solves as $solve) {
            if ($solve['pieces_count'] > $biggest['pieces_count']) {
                $biggest = $solve;
            }
        }

        return ['puzzleId' => $biggest['puzzle_id'], 'pieces' => $biggest['pieces_count']];
    }

    /**
     * Registered people the player solved pairs/team puzzles with, by shared solves - raw ids, up to 10 so that the read
     * model can still show 5 after leaving out the people the viewer must not see (guests and anonymous slots have no id).
     *
     * @param non-empty-list<RecapRow> $solves
     * @return list<array{playerId: string, solves: int}>
     */
    private function coPuzzlers(array $solves, string $playerId): array
    {
        /** @var array<string, int> $counts */
        $counts = [];

        foreach ($solves as $solve) {
            if ($solve['team'] === null) {
                continue;
            }

            $team = json_decode($solve['team'], true);
            $puzzlers = is_array($team) && is_array($team['puzzlers'] ?? null) ? $team['puzzlers'] : [];
            $seen = [];

            foreach ($puzzlers as $puzzler) {
                $memberId = is_array($puzzler) ? ($puzzler['player_id'] ?? null) : null;

                if (is_string($memberId) === false || Uuid::isValid($memberId) === false) {
                    continue;
                }

                $memberId = strtolower($memberId);

                if ($memberId === $playerId || isset($seen[$memberId])) {
                    continue;
                }

                $seen[$memberId] = true;
                $counts[$memberId] = ($counts[$memberId] ?? 0) + 1;
            }
        }

        uksort($counts, static fn (string $a, string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);

        $coPuzzlers = [];

        foreach (array_slice($counts, 0, self::CO_PUZZLERS, true) as $memberId => $count) {
            $coPuzzlers[] = ['playerId' => (string) $memberId, 'solves' => $count];
        }

        return $coPuzzlers;
    }

    /**
     * Events the player had a result at (an unfinished one too - they were there), with their first date and solves.
     * The date carries its precision (DatePrecision): a result known only to its month or year never shows a day.
     *
     * @param list<RecapRow> $rows
     * @return list<array{competitionId: string, date: string, precision: string, solves: int}>
     */
    private function events(array $rows): array
    {
        /** @var array<string, array{competitionId: string, date: string, precision: string, solves: int}> $events */
        $events = [];

        foreach ($rows as $row) {
            $competitionId = $row['competition_id'];

            if ($competitionId === null) {
                continue;
            }

            $events[$competitionId] ??= [
                'competitionId' => $competitionId,
                'date' => substr($row['solved_on'], 0, 10),
                'precision' => DatePrecision::ofStored($row['finished_at_precision'])->value,
                'solves' => 0,
            ];

            if ($row['is_solve']) {
                $events[$competitionId]['solves']++;
            }
        }

        $events = array_values($events);
        usort($events, static fn (array $a, array $b): int => [$a['date'], $a['competitionId']] <=> [$b['date'], $b['competitionId']]);

        return $events;
    }

    /**
     * The year in colour, from the puzzles' `colors` analyses (a puzzle whose picture is still secret has none here):
     *
     * - `puzzles`: every distinct puzzle of the year whose picture is not secret, in the order first solved, with its
     *   dominant colour when analysed (`hex`; mainOf()) - the colour slide's mosaic (MosaicOrder sorts and samples it when
     *   drawn; GetYearRecap leaves out what is secret by then); at most MOSAIC_STORED, taken evenly;
     * - `families`: each colour family's share of the analysed solves (a puzzle solved three times counts three times);
     * - `chips`: the three families that are the main colour (stripeOf(): the largest real colour, not grey, black or
     *   white) of the most solves.
     *
     * @param non-empty-list<RecapRow> $solves
     * @return null|array{puzzles?: list<array{puzzleId: string, hex?: string}>, families?: array<string, float>, chips?: list<array{family: string, hex: string, stripes: int}>}
     */
    private function colours(array $solves): null|array
    {
        $puzzleIds = array_values(array_unique(array_column(array_filter($solves, static fn (array $solve): bool => $solve['picture_hidden'] === false), 'puzzle_id')));

        if ($puzzleIds === []) {
            return null;
        }

        /** @var list<array{puzzle_id: string, palette: null|string, families: null|string}> $analyses */
        $analyses = $this->database->executeQuery(
            "SELECT a.puzzle_id, a.result -> 'palette' AS palette, a.result -> 'families' AS families
            FROM puzzle_image_analysis a
            WHERE a.analyzer = 'colors' AND a.puzzle_id IN (:puzzleIds)",
            ['puzzleIds' => $puzzleIds],
            ['puzzleIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        /** @var array<string, array{hex: string, family: string, families: array<string, float>}> $byPuzzle */
        $byPuzzle = [];
        /** @var array<string, string> $mainColours */
        $mainColours = [];

        foreach ($analyses as $analysis) {
            $palette = json_decode($analysis['palette'] ?? 'null', true);
            $main = $this->mainOf($palette);

            if ($main !== null) {
                $mainColours[$analysis['puzzle_id']] = $main;
            }

            $stripe = $this->stripeOf($palette);

            if ($stripe === null) {
                continue;
            }

            $families = [];
            $decoded = json_decode($analysis['families'] ?? 'null', true);

            foreach (is_array($decoded) ? $decoded : [] as $family => $share) {
                if (is_string($family) && (is_float($share) || is_int($share))) {
                    $families[$family] = (float) $share;
                }
            }

            $byPuzzle[$analysis['puzzle_id']] = $stripe + ['families' => $families];
        }

        $puzzles = [];

        foreach (MosaicOrder::sample($puzzleIds, self::MOSAIC_STORED) as $puzzleId) {
            $puzzleId = (string) $puzzleId;
            $puzzles[] = isset($mainColours[$puzzleId]) ? ['puzzleId' => $puzzleId, 'hex' => $mainColours[$puzzleId]] : ['puzzleId' => $puzzleId];
        }

        $analysed = 0;
        /** @var array<string, float> $familyTotals */
        $familyTotals = [];
        /** @var array<string, array<string, int>> $hexesByFamily */
        $hexesByFamily = [];

        foreach ($solves as $solve) {
            $analysis = $solve['picture_hidden'] ? null : ($byPuzzle[$solve['puzzle_id']] ?? null);

            if ($analysis === null) {
                continue;
            }

            $analysed++;
            $hexesByFamily[$analysis['family']][$analysis['hex']] = ($hexesByFamily[$analysis['family']][$analysis['hex']] ?? 0) + 1;

            foreach ($analysis['families'] as $family => $share) {
                $familyTotals[$family] = ($familyTotals[$family] ?? 0.0) + $share;
            }
        }

        if ($analysed === 0) {
            return ['puzzles' => $puzzles];
        }

        $families = array_map(static fn (float $total): float => round($total / $analysed, 4), $familyTotals);
        arsort($families);

        $chips = [];

        foreach ($hexesByFamily as $family => $hexes) {
            arsort($hexes);
            $chips[] = ['family' => (string) $family, 'hex' => (string) array_key_first($hexes), 'stripes' => array_sum($hexes)];
        }

        usort($chips, static fn (array $a, array $b): int => [$b['stripes'], $a['family']] <=> [$a['stripes'], $b['family']]);

        return [
            'puzzles' => $puzzles,
            'families' => $families,
            'chips' => array_slice($chips, 0, self::COLOUR_CHIPS),
        ];
    }

    /**
     * The colour a puzzle is sorted by in the mosaic: the dominant colour of its palette (MosaicOrder::dominant())
     */
    private function mainOf(mixed $palette): null|string
    {
        $colours = [];

        foreach (is_array($palette) ? $palette : [] as $entry) {
            $hex = is_array($entry) ? ($entry['hex'] ?? null) : null;
            $share = is_array($entry) ? ($entry['share'] ?? null) : null;

            if (is_string($hex) && (is_float($share) || is_int($share))) {
                $colours[] = [strtolower($hex), (float) $share];
            }
        }

        return MosaicOrder::dominant($colours);
    }

    /**
     * @return null|array{hex: string, family: string}
     */
    private function stripeOf(mixed $palette): null|array
    {
        $best = null;
        $bestShare = -1.0;

        foreach (is_array($palette) ? $palette : [] as $entry) {
            if (is_array($entry) === false) {
                continue;
            }

            $hex = $entry['hex'] ?? null;
            $family = $entry['family'] ?? null;
            $share = $entry['share'] ?? null;

            if (
                is_string($hex) === false
                || preg_match('/^#[0-9a-f]{6}$/i', $hex) !== 1
                || is_string($family) === false
                || in_array($family, self::NOT_A_COLOUR, true)
                || (is_float($share) === false && is_int($share) === false)
            ) {
                continue;
            }

            if ($share > $bestShare) {
                $bestShare = (float) $share;
                $best = ['hex' => strtolower($hex), 'family' => $family];
            }
        }

        return $best;
    }

    /**
     * The most frequent picture tags (themes, seasons, holidays, scenes; never an uncertain one) by distinct puzzles.
     *
     * @param non-empty-list<RecapRow> $solves
     * @return list<array{tag: string, puzzles: int}>
     */
    private function themes(array $solves, string $now): array
    {
        $facets = implode(', ', array_map(static fn (string $facet): string => "'{$facet}'", self::THEME_FACETS));

        /** @var list<array{tag_key: string, puzzles: int}> $rows */
        $rows = $this->database->executeQuery(
            "SELECT t.tag_key, COUNT(DISTINCT t.puzzle_id) AS puzzles
            FROM puzzle_tag t
            INNER JOIN puzzle p ON p.id = t.puzzle_id
            WHERE t.puzzle_id IN (:puzzleIds)
                AND t.uncertain = false
                AND split_part(t.tag_key, '.', 1) IN ({$facets})
                AND (p.hide_until IS NULL OR p.hide_until <= :now)
                AND (p.hide_image_until IS NULL OR p.hide_image_until <= :now)
            GROUP BY t.tag_key
            ORDER BY puzzles DESC, t.tag_key
            LIMIT " . self::THEMES,
            ['puzzleIds' => array_values(array_unique(array_column($solves, 'puzzle_id'))), 'now' => $now],
            ['puzzleIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        return array_map(static fn (array $row): array => ['tag' => $row['tag_key'], 'puzzles' => (int) $row['puzzles']], $rows);
    }

    /**
     * The fastest solo 500-piece time of the year and the player's own best before it - own tracked times only:
     * never a suspicious one, a relay team's result (no time of its own) or an imported event result (its time is the
     * organiser's sheet's, D4 of the event results import). "Before it" = the best before the year; a player whose
     * 500-piece times all fall in the year (joined this year) gets the best of the times before the fastest one (by
     * solve moment, logging moment, id - GetInsightsSoloResults' order). Only a fastest time with no own 500-piece time
     * before it at all leaves previousBest null: "your first 500-piece time" must be true.
     *
     * @param array{playerId: string, yearStart: string, yearEnd: string, now: string} $parameters
     * @return null|array{pieces: int, puzzleId: string, seconds: int, date: string, precision: string, previousBest: null|int, isNewBest: bool}
     */
    private function speed(array $parameters): null|array
    {
        $notRelay = IsRelayResult::notRelay('pst');
        $pieces = self::SPEED_PIECES;
        $withinClass = PiecesRange::sqlWithinClasses('p.pieces_count', [$pieces]);

        $query = <<<SQL
WITH timed AS (
    SELECT pst.id, pst.puzzle_id, pst.seconds_to_solve, COALESCE(pst.finished_at, pst.tracked_at) AS solved_on, pst.tracked_at, pst.finished_at_precision
    FROM puzzle_solving_time pst
    INNER JOIN puzzle p ON p.id = pst.puzzle_id
    WHERE pst.player_id = :playerId
        AND pst.puzzling_type = 'solo'
        AND pst.suspicious = false
        AND pst.seconds_to_solve IS NOT NULL
        AND pst.seconds_to_solve > 0
        AND {$notRelay}
        AND pst.created_via IS DISTINCT FROM 'event_import'
        AND {$withinClass}
        AND (p.hide_until IS NULL OR p.hide_until <= :now)
        AND COALESCE(pst.finished_at, pst.tracked_at) < :yearEnd
)
SELECT
    best.puzzle_id,
    best.seconds_to_solve,
    best.solved_on,
    best.finished_at_precision,
    COALESCE(
        (SELECT MIN(earlier.seconds_to_solve) FROM timed earlier WHERE earlier.solved_on < :yearStart),
        (
            SELECT MIN(earlier.seconds_to_solve)
            FROM timed earlier
            WHERE (earlier.solved_on, earlier.tracked_at, earlier.id) < (best.solved_on, best.tracked_at, best.id)
        )
    ) AS previous_best
FROM (
    SELECT timed.id, timed.puzzle_id, timed.seconds_to_solve, timed.solved_on, timed.tracked_at, timed.finished_at_precision
    FROM timed
    WHERE timed.solved_on >= :yearStart
    ORDER BY timed.seconds_to_solve, timed.solved_on, timed.id
    LIMIT 1
) best
SQL;

        /** @var false|array{puzzle_id: string, seconds_to_solve: int, solved_on: string, finished_at_precision: null|string, previous_best: null|int} $row */
        $row = $this->database->executeQuery($query, $parameters)->fetchAssociative();

        if ($row === false) {
            return null;
        }

        return [
            'pieces' => $pieces,
            'puzzleId' => $row['puzzle_id'],
            'seconds' => $row['seconds_to_solve'],
            'date' => substr($row['solved_on'], 0, 10),
            // A time known only to its month or year never shows a day
            'precision' => DatePrecision::ofStored($row['finished_at_precision'])->value,
            'previousBest' => $row['previous_best'],
            // The first 500 ever is a personal best too (previousBest null only then)
            'isNewBest' => $row['previous_best'] === null || $row['seconds_to_solve'] < $row['previous_best'],
        ];
    }

    /**
     * The longest run of consecutive active days (the calendar's rule) - the most recent one when several are as long.
     * A single day is no streak.
     *
     * @param list<string> $activeDays
     * @return null|array{days: int, from: string, to: string}
     */
    private function streak(array $activeDays): null|array
    {
        $streak = $this->streakCalculator->calculate($activeDays);

        if ($streak->longest < 2) {
            return null;
        }

        // longestStreakDates holds every run as long as the longest, one after another
        $run = array_slice($streak->longestStreakDates, -$streak->longest);

        return ['days' => $streak->longest, 'from' => $run[0], 'to' => $run[count($run) - 1]];
    }

    /**
     * @param array{playerId: string, yearStart: string, yearEnd: string, now: string} $parameters
     * @return null|array<string, float>
     */
    private function habits(array $parameters): null|array
    {
        $personResults = YearRecapPersonResults::sqlOfPlayer();
        $habits = YearRecapPersonResults::sqlHabits(PuzzledTier::FULL_FROM_SOLVES);

        /** @var false|array<string, mixed> $row */
        $row = $this->database->executeQuery(
            "WITH person_results AS ({$personResults}) {$habits}",
            $parameters,
        )->fetchAssociative();

        if ($row === false) {
            return null;
        }

        $habitValues = [];

        foreach (YearRecapPersonResults::habitColumns() as $column) {
            $value = $row[$column] ?? null;
            $habitValues[$column] = is_numeric($value) ? (float) $value : 0.0;
        }

        return $habitValues;
    }

    /**
     * The numbers behind each habit as the player knows them (YearRecapPersonResults::sqlHabitCounts()): habit =>
     * {count, of} - the personality slide says why with them ("12 of your 40 puzzles were at events")
     *
     * @param array{playerId: string, yearStart: string, yearEnd: string, now: string} $parameters
     * @return null|array<string, array{count: int, of: int}>
     */
    private function habitCounts(array $parameters): null|array
    {
        $personResults = YearRecapPersonResults::sqlOfPlayer();
        $habitCounts = YearRecapPersonResults::sqlHabitCounts(PuzzledTier::FULL_FROM_SOLVES);

        /** @var false|array<string, mixed> $row */
        $row = $this->database->executeQuery(
            "WITH person_results AS ({$personResults}) {$habitCounts}",
            $parameters,
        )->fetchAssociative();

        if ($row === false) {
            return null;
        }

        $counts = [];

        foreach (YearRecapPersonResults::habitColumns() as $column) {
            $count = $row[$column . '_count'] ?? null;
            $of = $row[$column . '_of'] ?? null;
            $counts[$column] = [
                'count' => is_numeric($count) ? (int) $count : 0,
                'of' => is_numeric($of) ? (int) $of : 0,
            ];
        }

        return $counts;
    }
}
