<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardNightState;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The league wizard's state, read from the league itself (creation-wizard.md "A league" - nothing of the wizard is
 * stored): the league with its home, divisions, sides, weeks and team count (1 statement), and its nights - every round mapped
 * into a week, with its event, start, limit, format and puzzles (1 statement). Organiser tooling behind LEAGUE_EDIT; a
 * night of an event the viewer may not COMPETITION_EDIT is masked before any page sees it (LeagueWizardPages::state():
 * no puzzle, no draft's name). Never fails on rules a later deploy wrote (`LeagueRules::fromArray()` reads
 * the shape only; an unreadable document is shown as the defaults).
 */
readonly final class GetLeagueWizardState
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function byId(string $leagueId): LeagueWizardState
    {
        /** @var false|array{id: string, name: string, description: null|string, category: string, rules: string, published: bool, series_id: null|string, organization_id: null|string, home_name: string, home_draft: bool, home_country: null|string, weeks: string, teams: int, divisions: string, sides: string} $league */
        $league = $this->database->fetchAssociative(<<<SQL
SELECT l.id::text AS id, l.name, l.description, l.category, l.rules::text AS rules, l.published_at IS NOT NULL AS published,
    l.series_id::text AS series_id, l.organization_id::text AS organization_id,
    COALESCE(cs.name, o.name) AS home_name,
    COALESCE(cs.is_draft, o.is_draft) AS home_draft,
    COALESCE(cs.location_country_code, o.country_code) AS home_country,
    COALESCE((
        SELECT json_agg(json_build_object(
            'id', lw.id::text, 'name', lw.name, 'startsOn', lw.starts_on, 'counts', lw.counts,
            'nights', (SELECT COUNT(*) FROM league_week_round lwr WHERE lwr.week_id = lw.id)
        ) ORDER BY lw.position, lw.id)
        FROM league_week lw WHERE lw.league_id = l.id
    ), '[]') AS weeks,
    (SELECT COUNT(*) FROM league_entrant le WHERE le.league_id = l.id AND le.removed_at IS NULL) AS teams,
    COALESCE((SELECT json_agg(json_build_object('id', d.id::text, 'name', d.name) ORDER BY d.position, d.id) FROM league_division d WHERE d.league_id = l.id), '[]') AS divisions,
    COALESCE((SELECT json_agg(json_build_object('id', g.id::text, 'name', g.name) ORDER BY g.position, g.id) FROM league_group g WHERE g.league_id = l.id), '[]') AS sides
FROM league l
LEFT JOIN competition_series cs ON cs.id = l.series_id
LEFT JOIN organization o ON o.id = l.organization_id
WHERE l.id::text = :leagueId
SQL, ['leagueId' => strtolower($leagueId)]);

        if ($league === false) {
            throw new LeagueNotFound();
        }

        /** @var list<array{week_id: string, week: int, round_id: string, round_name: string, competition_id: string, competition_name: string, competition_draft: bool, starts_at: string, timezone: null|string, country: null|string, series_country: null|string, minutes_limit: null|int, division_id: null|string, make_up: bool, place: null|string, side_id: null|string, puzzle_format: string, puzzles_to_solve: null|int, puzzles: string, day_known: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT lw.id::text AS week_id, lw.position AS week, cr.id::text AS round_id, cr.name AS round_name,
    c.id::text AS competition_id, c.name AS competition_name, c.is_draft AS competition_draft,
    cr.starts_at, cr.timezone, c.location_country_code AS country, cs.location_country_code AS series_country,
    cr.day_known, cr.minutes_limit, lwr.league_division_id::text AS division_id, lwr.make_up, lwr.place, lwr.league_group_id::text AS side_id, cr.puzzle_format, cr.puzzles_to_solve,
    COALESCE((
        SELECT json_agg(json_build_object('id', p.id::text, 'row', crp.id::text, 'name', p.name, 'pieces', p.pieces_count, 'secret', crp.hide_until_round_starts) ORDER BY crp.position, crp.id)
        FROM competition_round_puzzle crp
        INNER JOIN puzzle p ON p.id = crp.puzzle_id
        WHERE crp.round_id = cr.id
    ), '[]') AS puzzles
FROM league_week_round lwr
INNER JOIN league_week lw ON lw.id = lwr.week_id
INNER JOIN competition_round cr ON cr.id = lwr.round_id
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE lw.league_id::text = :leagueId
ORDER BY lw.position, c.name, c.id, cr.starts_at, cr.id, lwr.league_division_id
SQL, ['leagueId' => strtolower($leagueId)]);

        $nights = [];

        foreach ($rows as $row) {
            /** @var list<array{id: string, row: string, name: string, pieces: int, secret: bool}> $puzzles */
            $puzzles = json_decode($row['puzzles'], true);

            $nights[] = new LeagueWizardNightState(
                weekId: $row['week_id'],
                week: (int) $row['week'],
                roundId: $row['round_id'],
                roundName: $row['round_name'],
                competitionId: $row['competition_id'],
                competitionName: $row['competition_name'],
                competitionDraft: (bool) $row['competition_draft'],
                startsAt: new DateTimeImmutable($row['starts_at']),
                timezone: RoundTimezone::resolve($row['timezone'], $row['country'], $row['series_country']),
                minutesLimit: $row['minutes_limit'] === null ? null : (int) $row['minutes_limit'],
                divisionId: $row['division_id'],
                makeUp: (bool) $row['make_up'],
                puzzleFormat: RoundPuzzleFormat::tryFrom($row['puzzle_format']) ?? RoundPuzzleFormat::Total,
                puzzlesToSolve: $row['puzzles_to_solve'] === null ? null : (int) $row['puzzles_to_solve'],
                puzzleIds: array_map(static fn (array $puzzle): string => $puzzle['id'], $puzzles),
                puzzleNames: array_map(static fn (array $puzzle): string => sprintf('%s (%d)', $puzzle['name'], $puzzle['pieces']), $puzzles),
                place: $row['place'],
                sideId: $row['side_id'],
                secretPuzzleIds: array_values(array_map(static fn (array $puzzle): string => $puzzle['id'], array_filter($puzzles, static fn (array $puzzle): bool => $puzzle['secret']))),
                puzzleRows: array_column($puzzles, 'id', 'row'),
                dayKnown: (bool) $row['day_known'],
            );
        }

        /** @var list<array{id: string, name: string}> $divisions */
        $divisions = json_decode($league['divisions'], true);
        /** @var list<array{id: string, name: string}> $sides */
        $sides = json_decode($league['sides'], true);

        /** @var list<array{id: string, name: null|string, startsOn: null|string, counts: bool, nights: int}> $weekRows */
        $weekRows = json_decode($league['weeks'], true);
        $weeks = array_map(static fn (array $week): array => [...$week, 'startsOn' => $week['startsOn'] === null ? null : new DateTimeImmutable($week['startsOn'])], $weekRows);

        $rulesReadable = true;

        try {
            $rulesData = json_decode($league['rules'], true);
            $rules = LeagueRules::fromArray(is_array($rulesData) ? $rulesData : []);
        } catch (\Throwable) {
            $rules = new LeagueRules();
            $rulesReadable = false;
        }

        return new LeagueWizardState(
            leagueId: $league['id'],
            name: $league['name'],
            description: $league['description'],
            category: RoundCategory::from($league['category']),
            rules: $rules,
            published: (bool) $league['published'],
            seriesId: $league['series_id'],
            organizationId: $league['organization_id'],
            homeName: $league['home_name'],
            homeDraft: (bool) $league['home_draft'],
            homeCountryCode: $league['home_country'],
            weeksCount: count(array_filter($weeks, static fn (array $week): bool => $week['counts'])),
            weeks: $weeks,
            teamsCount: (int) $league['teams'],
            divisions: $divisions,
            sides: $sides,
            nights: $nights,
            rulesReadable: $rulesReadable,
        );
    }
}
