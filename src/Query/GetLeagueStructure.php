<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\League\LeaguePlanVisibility;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;

/**
 * A league's structure for LeagueReader in one statement (plan CORE): the league and its home (with the home's public
 * visibility), divisions, sides, weeks and every round mapped to a week - with its event's public visibility, whether it
 * is in the league's home, the limit, the pieces (per round puzzle), the puzzle of each round puzzle, whether its
 * results are published and whether anything is recorded. Rounds of draft or rejected events come with `public` false;
 * the reader decides what that means for each view.
 *
 * "Puzzles this season" (league-division-puzzles) rides along: each round's puzzles in the organiser's order with what the
 * site shows of them now - `hidden` = the round still keeps it secret entirely or the puzzle's site-wide hide_until
 * holds; `image_hidden` = its picture is kept back (a secret not revealed yet in either hide mode, an unboxed round or
 * puzzle before its results, hide_image_until) and the image is then not read at all; `usual_time` (solo) and `solved_times`
 * are the site's facts of a puzzle in a list. The same rule as
 * RoundPuzzlesVisibleNow (RoundPuzzleReveal::sqlHidden() / sqlImageHidden()); the organiser's choices per division
 * (`division_puzzles`) and the league's top-times setting. Divisions from the event (moving-divisions.md Part 1): each
 * league division's short mark and the league's map of event divisions (`event_divisions`).
 *
 * @phpstan-type LeagueStructurePuzzle array{round_puzzle_id: string, puzzle_id: string, name: string, pieces: int, brand: null|string, image: null|string, hidden: bool, image_hidden: bool, usual_time: null|int, solved_times: int}
 * @phpstan-type LeagueStructureRound array{week_id: string, round_id: string, division_id: null|string, make_up: bool, place: null|string, side_id: null|string, competition_id: string, competition_name: string, competition_slug: null|string, public: bool, in_home: bool, round_name: string, starts_at: DateTimeImmutable, timezone: string, timezone_assumed: bool, time_known: bool, day_known: bool, stopwatch_started_at: null|DateTimeImmutable, minutes_limit: null|int, category: string, puzzle_format: string, puzzles_to_solve: null|int, published: bool, recorded: bool, pieces_total: null|int, pieces_by_round_puzzle: array<string, int>, puzzle_by_round_puzzle: array<string, string>, puzzles: list<LeagueStructurePuzzle>}
 * @phpstan-type LeagueStructure array{id: string, name: string, slug: string, category: string, description: null|string, rules: array<mixed>, published: bool, series_id: null|string, organization_id: null|string, home_name: string, home_slug: null|string, home_organization_name: null|string, home_organization_public: bool, home_public: bool, divisions: list<array{id: string, name: string, short_name: null|string}>, event_divisions: array<string, string>, groups: list<array{id: string, name: string}>, weeks: list<array{id: string, position: int, name: null|string, starts_on: null|DateTimeImmutable, counts: bool}>, rounds: list<LeagueStructureRound>, show_top_times: bool, plan_visibility: LeaguePlanVisibility, division_puzzles: array<string, bool>}
 */
readonly final class GetLeagueStructure
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return LeagueStructure
     * @throws LeagueNotFound
     */
    public function byId(string $leagueId): array
    {
        if (Uuid::isValid($leagueId) === false) {
            throw new LeagueNotFound();
        }

        $competitionPublic = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $seriesPublic = str_replace('cs.', 'hs.', IsSeriesPubliclyVisible::SQL_CONDITION);
        $organizationPublic = str_replace('o.', 'ho.', IsOrganizationPubliclyVisible::SQL_CONDITION);
        // The series' organization is named publicly only when it is public itself (a public series may sit under a draft)
        $organizationVisible = IsOrganizationPubliclyVisible::SQL_CONDITION;
        $puzzleHidden = RoundPuzzleReveal::sqlHidden('crp', 'r');
        $puzzleImageHidden = RoundPuzzleReveal::sqlImageHidden('crp', 'r');
        $hidden = "(({$puzzleHidden} AND COALESCE(crp.hide_mode, 'entirely') = 'entirely') OR (p.hide_until IS NOT NULL AND p.hide_until > :now::timestamp))";
        $imageHidden = "({$puzzleImageHidden} OR (p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp))";

        /** @var false|array{id: string, name: string, slug: string, category: string, description: null|string, rules: string, event_divisions: null|string, published: bool, series_id: null|string, organization_id: null|string, home_name: null|string, home_slug: null|string, home_organization_name: null|string, home_organization_public: null|bool, home_public: null|bool, divisions: null|string, groups: null|string, weeks: null|string, rounds: null|string, puzzle_top_times: bool, plan_visibility: string, division_puzzles: null|string} $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT
    l.id, l.name, l.slug, l.category, l.description, l.rules, l.published_at IS NOT NULL AS published, l.series_id, l.organization_id, l.puzzle_top_times, l.plan_visibility,
    (SELECT json_agg(json_build_object('division_id', ldp.league_division_id, 'puzzle_id', ldp.puzzle_id, 'shown', ldp.shown)) FROM league_division_puzzle ldp WHERE ldp.league_id = l.id) AS division_puzzles,
    COALESCE(hs.name, ho.name) AS home_name,
    COALESCE(hs.slug, ho.slug) AS home_slug,
    hso.name AS home_organization_name,
    EXISTS (SELECT 1 FROM organization o WHERE o.id = hs.organization_id AND {$organizationVisible}) AS home_organization_public,
    CASE WHEN l.series_id IS NOT NULL THEN {$seriesPublic} ELSE {$organizationPublic} END AS home_public,
    (SELECT json_agg(json_build_object('id', d.id, 'name', d.name, 'short_name', d.short_name) ORDER BY d.position, d.id) FROM league_division d WHERE d.league_id = l.id) AS divisions,
    (SELECT json_object_agg(m.competition_division_id, m.league_division_id) FROM league_division_event_division m WHERE m.league_id = l.id) AS event_divisions,
    (SELECT json_agg(json_build_object('id', g.id, 'name', g.name) ORDER BY g.position, g.id) FROM league_group g WHERE g.league_id = l.id) AS groups,
    (SELECT json_agg(json_build_object('id', w.id, 'position', w.position, 'name', w.name, 'starts_on', w.starts_on, 'counts', w.counts) ORDER BY w.position, w.id) FROM league_week w WHERE w.league_id = l.id) AS weeks,
    (
        SELECT json_agg(json_build_object(
            'week_id', w.id,
            'round_id', r.id,
            'division_id', lwr.league_division_id,
            'make_up', lwr.make_up,
            'place', lwr.place,
            'side_id', lwr.league_group_id,
            'competition_id', c.id,
            'competition_name', c.name,
            'competition_slug', c.slug,
            'public', {$competitionPublic},
            'in_home', CASE WHEN l.series_id IS NOT NULL THEN c.series_id IS NOT DISTINCT FROM l.series_id ELSE (c.organization_id = l.organization_id OR cs.organization_id = l.organization_id) IS TRUE END,
            'round_name', r.name,
            'starts_at', r.starts_at,
            'stored_timezone', r.timezone,
            'country', c.location_country_code,
            'series_country', cs.location_country_code,
            'time_known', r.start_time_known,
            'day_known', r.day_known,
            'stopwatch_started_at', CASE WHEN r.stopwatch_started_at IS NOT NULL THEN COALESCE(r.stopwatch_first_started_at, r.stopwatch_started_at) END,
            'minutes_limit', r.minutes_limit,
            'category', r.category,
            'puzzle_format', r.puzzle_format,
            'puzzles_to_solve', r.puzzles_to_solve,
            'published', r.results_published_at IS NOT NULL,
            'recorded', EXISTS (SELECT 1 FROM competition_participant_round cpr WHERE cpr.round_id = r.id AND cpr.result_entered_at IS NOT NULL)
                OR EXISTS (SELECT 1 FROM competition_team ct WHERE ct.round_id = r.id AND ct.result_entered_at IS NOT NULL),
            'pieces_total', (SELECT CASE WHEN bool_and(p.pieces_count > 0) THEN SUM(p.pieces_count) END FROM competition_round_puzzle crp INNER JOIN puzzle p ON p.id = crp.puzzle_id WHERE crp.round_id = r.id),
            'pieces_by_round_puzzle', (SELECT json_object_agg(crp.id, p.pieces_count) FROM competition_round_puzzle crp INNER JOIN puzzle p ON p.id = crp.puzzle_id WHERE crp.round_id = r.id),
            'puzzle_by_round_puzzle', (SELECT json_object_agg(crp.id, crp.puzzle_id) FROM competition_round_puzzle crp WHERE crp.round_id = r.id),
            'puzzles', (
                SELECT json_agg(json_build_object(
                    'round_puzzle_id', crp.id,
                    'puzzle_id', p.id,
                    'name', p.name,
                    'pieces', p.pieces_count,
                    'brand', m.name,
                    'image', CASE WHEN {$imageHidden} THEN NULL ELSE p.image END,
                    'hidden', {$hidden},
                    'image_hidden', {$imageHidden},
                    'usual_time', NULLIF(ps.median_time_solo, ps.fastest_time_solo),
                    'solved_times', ps.solved_times_count
                ) ORDER BY crp.position NULLS LAST, p.name, crp.id)
                FROM competition_round_puzzle crp
                INNER JOIN puzzle p ON p.id = crp.puzzle_id
                LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
                LEFT JOIN puzzle_statistics ps ON ps.puzzle_id = p.id
                WHERE crp.round_id = r.id
            )
        ) ORDER BY w.position, r.starts_at, r.id, night_division.position NULLS FIRST, lwr.id)
        FROM league_week_round lwr
        LEFT JOIN league_division night_division ON night_division.id = lwr.league_division_id
        INNER JOIN league_week w ON w.id = lwr.week_id
        INNER JOIN competition_round r ON r.id = lwr.round_id
        INNER JOIN competition c ON c.id = r.competition_id
        LEFT JOIN competition_series cs ON cs.id = c.series_id
        WHERE w.league_id = l.id
    ) AS rounds
FROM league l
LEFT JOIN competition_series hs ON hs.id = l.series_id
LEFT JOIN organization hso ON hso.id = hs.organization_id
LEFT JOIN organization ho ON ho.id = l.organization_id
WHERE l.id = :leagueId AND l.kind = 'season'
SQL, [
            'leagueId' => $leagueId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        if ($row === false || $row['home_name'] === null) {
            throw new LeagueNotFound();
        }

        $rules = json_decode($row['rules'], true, flags: JSON_THROW_ON_ERROR);

        return [
            'id' => $row['id'],
            'name' => $row['name'],
            'slug' => $row['slug'],
            'category' => $row['category'],
            'description' => $row['description'],
            'rules' => is_array($rules) ? $rules : [],
            'published' => $row['published'],
            'series_id' => $row['series_id'],
            'organization_id' => $row['organization_id'],
            'home_name' => $row['home_name'],
            'home_slug' => $row['home_slug'],
            'home_organization_name' => $row['home_organization_name'],
            'home_organization_public' => $row['home_organization_public'] === true,
            'home_public' => $row['home_public'] === true,
            'divisions' => array_map(static fn (array $item): array => ['id' => self::string($item['id'] ?? ''), 'name' => self::string($item['name'] ?? ''), 'short_name' => is_string($item['short_name'] ?? null) ? $item['short_name'] : null], self::list($row['divisions'])),
            'event_divisions' => self::eventDivisions($row['event_divisions']),
            'groups' => array_map(static fn (array $item): array => ['id' => self::string($item['id'] ?? ''), 'name' => self::string($item['name'] ?? '')], self::list($row['groups'])),
            'weeks' => array_map(static fn (array $item): array => [
                'id' => self::string($item['id'] ?? ''),
                'position' => self::int($item['position'] ?? 0) ?? 0,
                'name' => is_string($item['name'] ?? null) ? $item['name'] : null,
                'starts_on' => is_string($item['starts_on'] ?? null) ? new DateTimeImmutable($item['starts_on']) : null,
                'counts' => ($item['counts'] ?? false) === true,
            ], self::list($row['weeks'])),
            'rounds' => array_map(self::round(...), self::list($row['rounds'])),
            'show_top_times' => $row['puzzle_top_times'] === true,
            // For the plan's own reader only - the league's public answers never tell it
            'plan_visibility' => LeaguePlanVisibility::from($row['plan_visibility']),
            'division_puzzles' => self::choices($row['division_puzzles']),
        ];
    }

    /**
     * @return array<string, string> event division id => league division id (lower case) - moving-divisions.md Part 1
     */
    private static function eventDivisions(null|string $json): array
    {
        $decoded = $json !== null ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : null;
        $map = [];

        foreach (is_array($decoded) ? $decoded : [] as $eventDivisionId => $leagueDivisionId) {
            if (is_string($leagueDivisionId)) {
                $map[strtolower((string) $eventDivisionId)] = strtolower($leagueDivisionId);
            }
        }

        return $map;
    }

    /**
     * @return array<string, bool> "division id|puzzle id" (lower case) => shown
     */
    private static function choices(null|string $json): array
    {
        $choices = [];

        foreach (self::list($json) as $item) {
            $choices[strtolower(self::string($item['division_id'] ?? '')) . '|' . strtolower(self::string($item['puzzle_id'] ?? ''))] = ($item['shown'] ?? false) === true;
        }

        return $choices;
    }

    /**
     * @param array<mixed> $item
     * @return LeagueStructurePuzzle
     */
    private static function puzzle(array $item): array
    {
        return [
            'round_puzzle_id' => strtolower(self::string($item['round_puzzle_id'] ?? '')),
            'puzzle_id' => strtolower(self::string($item['puzzle_id'] ?? '')),
            'name' => self::string($item['name'] ?? ''),
            'pieces' => self::int($item['pieces'] ?? null) ?? 0,
            'brand' => is_string($item['brand'] ?? null) ? $item['brand'] : null,
            'image' => is_string($item['image'] ?? null) ? $item['image'] : null,
            // Fails closed: anything but a plain false hides
            'hidden' => ($item['hidden'] ?? true) !== false,
            'image_hidden' => ($item['image_hidden'] ?? true) !== false,
            'usual_time' => self::int($item['usual_time'] ?? null),
            'solved_times' => self::int($item['solved_times'] ?? null) ?? 0,
        ];
    }

    /**
     * @param array<mixed> $item
     * @return LeagueStructureRound
     */
    private static function round(array $item): array
    {
        return [
            'week_id' => self::string($item['week_id'] ?? ''),
            'round_id' => self::string($item['round_id'] ?? ''),
            'division_id' => is_string($item['division_id'] ?? null) ? $item['division_id'] : null,
            'make_up' => ($item['make_up'] ?? false) === true,
            'place' => is_string($item['place'] ?? null) ? $item['place'] : null,
            'side_id' => is_string($item['side_id'] ?? null) ? strtolower($item['side_id']) : null,
            'competition_id' => self::string($item['competition_id'] ?? ''),
            'competition_name' => self::string($item['competition_name'] ?? ''),
            'competition_slug' => is_string($item['competition_slug'] ?? null) ? $item['competition_slug'] : null,
            'public' => ($item['public'] ?? false) === true,
            'in_home' => ($item['in_home'] ?? false) === true,
            'round_name' => self::string($item['round_name'] ?? ''),
            'starts_at' => new DateTimeImmutable(self::string($item['starts_at'] ?? '1970-01-01')),
            // The zone the night is shown in (RoundTimezone - the round's own, else its event's or series' country)
            'timezone' => RoundTimezone::resolve(
                is_string($item['stored_timezone'] ?? null) ? $item['stored_timezone'] : null,
                is_string($item['country'] ?? null) ? $item['country'] : null,
                is_string($item['series_country'] ?? null) ? $item['series_country'] : null,
            ),
            'timezone_assumed' => RoundTimezone::isAssumed(
                is_string($item['stored_timezone'] ?? null) ? $item['stored_timezone'] : null,
                is_string($item['country'] ?? null) ? $item['country'] : null,
                is_string($item['series_country'] ?? null) ? $item['series_country'] : null,
            ),
            'time_known' => ($item['time_known'] ?? true) === true,
            // false = played on one of the 7 days from starts_at (RoundDay)
            'day_known' => ($item['day_known'] ?? true) === true,
            // CompetitionRound::stopwatchOriginalStartAt() - may be a start set for later
            'stopwatch_started_at' => is_string($item['stopwatch_started_at'] ?? null) ? new DateTimeImmutable($item['stopwatch_started_at']) : null,
            'minutes_limit' => self::int($item['minutes_limit'] ?? null),
            'category' => self::string($item['category'] ?? ''),
            'puzzle_format' => self::string($item['puzzle_format'] ?? ''),
            'puzzles_to_solve' => self::int($item['puzzles_to_solve'] ?? null),
            'published' => ($item['published'] ?? false) === true,
            'recorded' => ($item['recorded'] ?? false) === true,
            'pieces_total' => self::int($item['pieces_total'] ?? null),
            'pieces_by_round_puzzle' => array_map(static fn (mixed $count): int => self::int($count) ?? 0, self::map($item['pieces_by_round_puzzle'] ?? null)),
            'puzzle_by_round_puzzle' => array_map(static fn (mixed $id): string => self::string($id), self::map($item['puzzle_by_round_puzzle'] ?? null)),
            'puzzles' => array_map(self::puzzle(...), array_values(array_filter(is_array($item['puzzles'] ?? null) ? $item['puzzles'] : [], is_array(...)))),
        ];
    }

    /**
     * @return list<array<mixed>>
     */
    private static function list(null|string $json): array
    {
        $items = $json !== null ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : [];

        return is_array($items) ? array_values(array_filter($items, is_array(...))) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $map = [];

        foreach ($value as $key => $item) {
            $map[strtolower((string) $key)] = $item;
        }

        return $map;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : '');
    }

    private static function int(mixed $value): null|int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
