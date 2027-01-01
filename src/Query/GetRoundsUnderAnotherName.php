<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\RoundsUnderAnotherName;
use SpeedPuzzling\Web\Results\RoundUnderAnotherName;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RoundStartWindow;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * THE rule of what becomes of somebody's rounds when they take over another name of the event (docs/features/
 * competitions-management/participant-linking.md "Rounds when somebody takes over another name") - read by the pages that
 * tell them, by the claims that do it (under the event's lock) and by the participants sheet's approval, so what is told
 * is what happens.
 *
 * Theirs are the rounds of a row they made themselves, and on a name of the organiser's list the ones they asked for. Of
 * these a round still ahead is given back; the place in one that has begun goes along, and so does one in a pair or team
 * registered as a whole: the others count on it. Not with an official result: that stays where it was recorded. An online event is as it was (docs/TODO.md): nothing of it is here.
 */
readonly final class GetRoundsUnderAnotherName
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function ofPlayer(string $competitionId, string $playerId): RoundsUnderAnotherName
    {
        return $this->ofPlayers($competitionId, [$playerId])[strtolower($playerId)] ?? new RoundsUnderAnotherName();
    }

    /**
     * @param list<string> $playerIds
     *
     * @return array<string, RoundsUnderAnotherName> player id => theirs, only who has any
     */
    public function ofPlayers(string $competitionId, array $playerIds): array
    {
        if ($playerIds === []) {
            return [];
        }

        $isOnline = EventIsOnline::sql('c', 'cs');
        $selfJoined = ParticipantSource::SelfJoined->value;
        $entryHasResult = OfficialResultsGuard::sqlEntryHoldsOfficialData('cpr');
        $teamHasResult = OfficialResultsGuard::sqlEntryHoldsOfficialData('ct');

        /** @var list<array{player_id: string, participant_id: string, round_id: string, name: string, generated_name: null|string, starts_at: string, start_time_known: bool, day_known: bool, timezone: null|string, country_code: null|string, series_country_code: null|string, stopwatch_status: null|string, stopwatch_started_at: null|string, entry_id: null|string, team_id: null|string, is_in_whole_team: bool, is_recorded: bool, is_with_others: bool, takes_times: bool, has_sent_a_time: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    own.player_id,
    own.id AS participant_id,
    cr.id AS round_id,
    cr.name,
    cr.generated_name,
    cr.starts_at,
    cr.start_time_known,
    cr.day_known,
    cr.timezone,
    c.location_country_code AS country_code,
    cs.location_country_code AS series_country_code,
    cr.stopwatch_status,
    cr.stopwatch_started_at,
    cpr.id AS entry_id,
    cpr.team_id,
    (cr.registers_whole_teams AND cpr.team_id IS NOT NULL) AS is_in_whole_team,
    (cpr.id IS NOT NULL AND (
        {$entryHasResult}
        OR COALESCE({$teamHasResult}, false)
        OR EXISTS (SELECT 1 FROM online_entry oe WHERE oe.entry_id = cpr.id)
    )) AS is_recorded,
    EXISTS (
        SELECT 1
        FROM competition_participant_round partner
        INNER JOIN competition_participant partner_person ON partner_person.id = partner.participant_id
        WHERE partner.team_id = cpr.team_id AND partner.id <> cpr.id AND partner_person.deleted_at IS NULL
    ) AS is_with_others,
    (c.competitor_pages AND c.time_proposals) AS takes_times,
    EXISTS (
        SELECT 1
        FROM competition_time_proposal sent
        WHERE sent.proposed_by_player_id = own.player_id
            AND (sent.participant_round_id = cpr.id OR sent.team_id = cpr.team_id)
    ) AS has_sent_a_time
FROM competition_participant own
INNER JOIN competition c ON c.id = own.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
INNER JOIN competition_round cr ON cr.competition_id = c.id
LEFT JOIN competition_participant_round cpr ON cpr.participant_id = own.id AND cpr.round_id = cr.id
LEFT JOIN competition_team ct ON ct.id = cpr.team_id
LEFT JOIN competition_round_registration crr ON crr.participant_id = own.id AND crr.round_id = cr.id
WHERE own.competition_id = :competitionId
    AND own.player_id IN (:playerIds)
    AND own.deleted_at IS NULL
    AND (cpr.id IS NOT NULL OR crr.waiting_since IS NOT NULL)
    AND (own.source = '{$selfJoined}' OR (c.registration_managed AND c.registration_by_round AND crr.registered_at IS NOT NULL))
    AND NOT ({$isOnline})
ORDER BY cr.starts_at, cr.name, cr.id, own.id
SQL,
            ['competitionId' => $competitionId, 'playerIds' => $playerIds],
            ['playerIds' => ArrayParameterType::STRING],
        );

        $now = $this->clock->now();
        $givenBack = [];
        $goingAlong = [];

        foreach ($rows as $row) {
            $playerId = strtolower($row['player_id']);
            $stopwatchStartedAt = $row['stopwatch_started_at'] !== null ? new DateTimeImmutable($row['stopwatch_started_at']) : null;
            $isAhead = RoundStartWindow::isAhead(
                $now,
                new DateTimeImmutable($row['starts_at']),
                $row['start_time_known'],
                $row['day_known'],
                RoundTimezone::resolve($row['timezone'], $row['country_code'], $row['series_country_code']),
                $row['stopwatch_status'],
                $stopwatchStartedAt,
            );
            $round = new RoundUnderAnotherName(
                participantId: strtolower($row['participant_id']),
                roundId: strtolower($row['round_id']),
                name: $row['name'],
                generatedName: GeneratedRoundName::fromJson($row['generated_name']),
                entryId: $row['entry_id'] !== null ? strtolower($row['entry_id']) : null,
                teamId: $row['team_id'] !== null ? strtolower($row['team_id']) : null,
                isWithOthers: $row['is_with_others'],
                isRunningWithoutTheirTime: $row['takes_times']
                    && $row['has_sent_a_time'] === false
                    && RoundStopwatchStatus::at($row['stopwatch_status'], $stopwatchStartedAt, $now) === RoundStopwatchStatus::RUNNING,
            );

            if ($isAhead && $row['is_in_whole_team'] === false) {
                $givenBack[$playerId][] = $round;
            } elseif ($round->entryId !== null && $row['is_recorded'] === false) {
                $goingAlong[$playerId][] = $round;
            }
        }

        $players = [];

        foreach (array_keys($givenBack + $goingAlong) as $playerId) {
            $players[$playerId] = new RoundsUnderAnotherName($givenBack[$playerId] ?? [], $goingAlong[$playerId] ?? []);
        }

        return $players;
    }
}
