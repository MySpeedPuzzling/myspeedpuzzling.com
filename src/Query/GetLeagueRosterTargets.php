<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterEvent;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterRound;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterTargets;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The organiser's roster import (docs/features/leagues/roster-import.md): the league, its divisions and sides, the
 * rounds of its weeks with their events, and its teams by ticket - organiser-only, behind LEAGUE_EDIT (drafts are the
 * organiser's own events). Four statements.
 */
readonly final class GetLeagueRosterTargets
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function byId(string $leagueId): LeagueRosterTargets
    {
        $league = $this->database->fetchAssociative(<<<SQL
SELECT l.id, l.name, l.category,
    COALESCE((SELECT json_agg(json_build_array(d.id, d.name) ORDER BY d.position, d.id) FROM league_division d WHERE d.league_id = l.id), '[]') AS divisions,
    COALESCE((SELECT json_agg(json_build_array(g.id, g.name) ORDER BY g.position, g.id) FROM league_group g WHERE g.league_id = l.id), '[]') AS sides,
    (SELECT COUNT(*) FROM league_entrant e WHERE e.league_id = l.id) AS teams
FROM league l
WHERE l.id = :leagueId
SQL, ['leagueId' => $leagueId]);

        if ($league === false) {
            throw new LeagueNotFound();
        }

        $rounds = $this->database->fetchAllAssociative(<<<SQL
SELECT c.id AS competition_id, c.name AS competition_name, cr.id AS round_id, cr.name AS round_name, cr.starts_at, cr.day_known,
    cr.timezone, c.location_country_code, cs.location_country_code AS series_country_code,
    lwr.league_division_id, lwr.make_up, lw.position AS week, lwr.place, lwr.league_group_id,
    EXISTS (SELECT 1 FROM competition_participant_round cpr WHERE cpr.round_id = cr.id AND cpr.result_entered_at IS NOT NULL)
        OR EXISTS (SELECT 1 FROM competition_team ct WHERE ct.round_id = cr.id AND ct.result_entered_at IS NOT NULL) AS recorded
FROM league_week_round lwr
INNER JOIN league_week lw ON lw.id = lwr.week_id
INNER JOIN competition_round cr ON cr.id = lwr.round_id
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE lw.league_id = :leagueId
ORDER BY c.name, c.id, cr.starts_at, cr.id
SQL, ['leagueId' => $leagueId]);

        $teams = $this->database->fetchAllAssociative(<<<SQL
SELECT t.external_id, e.id, e.name, e.removed_at, e.division_id, e.group_id
FROM league_entrant_ticket t
INNER JOIN league_entrant e ON e.id = t.entrant_id
WHERE t.league_id = :leagueId
ORDER BY t.external_id
SQL, ['leagueId' => $leagueId]);

        // Where a ticket was imported before: a team already playing at a venue stays there on a re-import
        $placed = $this->database->fetchAllAssociative(<<<SQL
SELECT DISTINCT ON (lower(trim(cp.external_id))) lower(trim(cp.external_id)) AS ticket, cp.competition_id,
    (
        SELECT json_agg(DISTINCT lwr.place) FROM competition_participant_round cpr
        INNER JOIN league_week_round lwr ON lwr.round_id = cpr.round_id
        INNER JOIN league_week lw ON lw.id = lwr.week_id
        WHERE cpr.participant_id = cp.id AND lw.league_id = :leagueId AND lwr.place IS NOT NULL AND lwr.make_up = false
    ) AS places
FROM competition_participant cp
WHERE cp.deleted_at IS NULL
    AND cp.external_id IS NOT NULL
    AND cp.competition_id IN (
        SELECT cr.competition_id FROM league_week_round lwr
        INNER JOIN league_week lw ON lw.id = lwr.week_id
        INNER JOIN competition_round cr ON cr.id = lwr.round_id
        WHERE lw.league_id = :leagueId
    )
ORDER BY lower(trim(cp.external_id)), cp.competition_id
SQL, ['leagueId' => $leagueId]);

        // The league nights a ticket's participant is already entered in: a re-import keeps them, past or not
        $entered = $this->database->fetchAllAssociative(<<<SQL
SELECT DISTINCT lower(trim(cp.external_id)) AS ticket, cpr.round_id
FROM competition_participant_round cpr
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
WHERE cp.deleted_at IS NULL
    AND cp.external_id IS NOT NULL
    AND cpr.round_id IN (
        SELECT lwr.round_id FROM league_week_round lwr
        INNER JOIN league_week lw ON lw.id = lwr.week_id
        WHERE lw.league_id = :leagueId
    )
ORDER BY 1, 2
SQL, ['leagueId' => $leagueId]);

        $roundsOfTicket = [];

        foreach ($entered as $row) {
            $roundsOfTicket[self::text($row['ticket'])][] = self::text($row['round_id']);
        }

        $eventOfTicket = [];
        $placesOfTicket = [];

        foreach ($placed as $row) {
            $eventOfTicket[self::text($row['ticket'])] = self::text($row['competition_id']);

            // The places of the regular nights it is entered in - a re-import keeps a team at its place
            $places = json_decode(self::nullable($row['places']) ?? '[]', true);

            if (is_array($places) && $places !== []) {
                $placesOfTicket[self::text($row['ticket'])] = array_values(array_map(strval(...), array_filter($places, is_string(...))));
            }
        }

        /** @var array<string, array{name: string, rounds: list<LeagueRosterRound>}> $events */
        $events = [];

        foreach ($rounds as $row) {
            $zone = new DateTimeZone(RoundTimezone::resolve(self::nullable($row['timezone']), self::nullable($row['location_country_code']), self::nullable($row['series_country_code'])));
            $startsAt = new DateTimeImmutable(self::text($row['starts_at']), new DateTimeZone('UTC'));
            $competitionId = self::text($row['competition_id']);

            $events[$competitionId]['name'] = self::text($row['competition_name']);
            $events[$competitionId]['rounds'][] = new LeagueRosterRound(
                id: self::text($row['round_id']),
                name: self::text($row['round_name']),
                startsAt: $startsAt,
                weekday: (bool) $row['day_known'] ? (int) $startsAt->setTimezone($zone)->format('N') : null,
                divisionId: self::nullable($row['league_division_id']),
                makeUp: (bool) $row['make_up'],
                week: (int) self::text($row['week']),
                place: self::nullable($row['place']),
                sideId: self::nullable($row['league_group_id']),
                recorded: (bool) $row['recorded'],
                latestStartsAt: RoundDay::latestStart($startsAt, (bool) $row['day_known']),
            );
        }

        $teamsByTicket = [];
        $state = [];

        foreach ($teams as $row) {
            $ticket = self::text($row['external_id']);
            $teamsByTicket[$ticket] = [
                'entrantId' => self::text($row['id']),
                'name' => self::text($row['name']),
                'removed' => $row['removed_at'] !== null,
                'divisionId' => self::nullable($row['division_id']),
                'sideId' => self::nullable($row['group_id']),
            ];
            $state[] = [$ticket, $teamsByTicket[$ticket]];
        }

        return new LeagueRosterTargets(
            leagueId: self::text($league['id']),
            name: self::text($league['name']),
            category: RoundCategory::from(self::text($league['category'])),
            divisions: self::pairs($league['divisions']),
            sides: self::pairs($league['sides']),
            events: array_map(
                static fn (string $id, array $event): LeagueRosterEvent => new LeagueRosterEvent($id, $event['name'], $event['rounds']),
                array_map(strval(...), array_keys($events)),
                array_values($events),
            ),
            teamsByTicket: $teamsByTicket,
            eventOfTicket: $eventOfTicket,
            placesOfTicket: $placesOfTicket,
            teamCount: (int) self::text($league['teams']),
            stateHash: hash('sha256', json_encode($state, JSON_THROW_ON_ERROR)),
            roundsOfTicket: $roundsOfTicket,
        );
    }

    /**
     * Only the teams and tickets - what the confirm re-checks inside its transaction.
     */
    public function stateHash(string $leagueId): string
    {
        return $this->byId($leagueId)->stateHash;
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private static function pairs(mixed $json): array
    {
        $decoded = json_decode(self::text($json), true);
        $pairs = [];

        foreach (is_array($decoded) ? $decoded : [] as $item) {
            if (is_array($item) && is_string($item[0] ?? null) && is_string($item[1] ?? null)) {
                $pairs[] = ['id' => $item[0], 'name' => $item[1]];
            }
        }

        return $pairs;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function nullable(mixed $value): null|string
    {
        return is_string($value) ? $value : null;
    }
}
