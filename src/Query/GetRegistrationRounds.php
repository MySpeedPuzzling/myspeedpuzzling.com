<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\RegistrationRound;
use SpeedPuzzling\Web\Results\RoundDivision;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundRegistrationState;
use SpeedPuzzling\Web\Value\RoundStartWindow;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The rounds of an event where people choose their rounds (docs/features/competitions-management/registration.md "Per
 * round"), by start: places taken, people waiting, places of their own. One statement - read by the choice, by the
 * organiser's pages and, inside the event's lock, by the registration itself.
 *
 * The place is its league night's (`league_week_round.place`) - of a published league only: the choice is public.
 */
readonly final class GetRegistrationRounds
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, RegistrationRound> round id => round
     */
    public function ofCompetition(string $competitionId): array
    {
        $going = CompetitionParticipantGoing::sql('cp');
        $isWaiting = RoundRegistrationState::sqlIsWaiting('crr', 'wp');
        $divisions = RoundDivisionsJson::sql('cr.id');
        $taken = TeamPlaces::sqlTakenIn('cr', 'held.taken');

        /** @var list<array{id: string, name: string, generated_name: null|string, category: string, starts_at: string, timezone: null|string, start_time_known: bool, day_known: bool, stopwatch_status: null|string, stopwatch_started_at: null|string, registration_capacity: null|int, registration_left_out: bool, registers_whole_teams: bool, team_size: null|int, country_code: null|string, series_country_code: null|string, place: null|string, taken: int, waiting: int, divisions: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    cr.id,
    cr.name,
    cr.generated_name,
    cr.category,
    cr.starts_at,
    cr.timezone,
    cr.start_time_known,
    cr.day_known,
    cr.stopwatch_status,
    cr.stopwatch_started_at,
    cr.registration_capacity,
    cr.registration_left_out,
    cr.registers_whole_teams,
    cr.team_size,
    c.location_country_code AS country_code,
    cs.location_country_code AS series_country_code,
    (
        SELECT MIN(lwr.place)
        FROM league_week_round lwr
        INNER JOIN league_week lw ON lw.id = lwr.week_id
        INNER JOIN league l ON l.id = lw.league_id
        WHERE lwr.round_id = cr.id AND l.published_at IS NOT NULL
    ) AS place,
    {$taken} AS taken,
    (
        SELECT COUNT(*)
        FROM competition_round_registration crr
        INNER JOIN competition_participant wp ON wp.id = crr.participant_id
        WHERE crr.round_id = cr.id AND {$isWaiting}
    ) AS waiting,
    {$divisions} AS divisions
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
CROSS JOIN LATERAL (
    SELECT COUNT(*) AS taken
    FROM competition_participant_round cpr
    INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
    WHERE cpr.round_id = cr.id AND {$going}
) held
WHERE cr.competition_id = :competitionId
ORDER BY cr.starts_at, cr.name, cr.id
SQL,
            ['competitionId' => $competitionId],
        );

        $now = $this->clock->now();
        $rounds = [];

        foreach ($rows as $row) {
            $id = strtolower($row['id']);
            $timezone = RoundTimezone::resolve($row['timezone'], $row['country_code'], $row['series_country_code']);
            $startsAt = new DateTimeImmutable($row['starts_at']);
            $teamSize = RoundCategory::from($row['category'])->expectedTeamSize($row['team_size']);

            $rounds[$id] = new RegistrationRound(
                id: $id,
                name: $row['name'],
                generatedName: GeneratedRoundName::fromJson($row['generated_name']),
                category: RoundCategory::from($row['category']),
                startsAt: $startsAt,
                localStart: RoundTimezone::toLocal($startsAt, $timezone),
                timezone: $timezone,
                startTimeKnown: $row['start_time_known'],
                dayKnown: $row['day_known'],
                place: $row['place'],
                capacity: $row['registration_capacity'],
                leftOut: $row['registration_left_out'],
                isAhead: RoundStartWindow::isAhead(
                    $now,
                    $startsAt,
                    $row['start_time_known'],
                    $row['day_known'],
                    $timezone,
                    $row['stopwatch_status'],
                    $row['stopwatch_started_at'] !== null ? new DateTimeImmutable($row['stopwatch_started_at']) : null,
                ),
                taken: $row['taken'],
                waiting: $row['waiting'],
                divisions: RoundDivision::listFromJson($row['divisions']),
                teamPlaces: $row['registers_whole_teams'] ? $teamSize : null,
                teamSize: $teamSize,
            );
        }

        return $rounds;
    }
}
