<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\PersonsTeam;
use SpeedPuzzling\Web\Results\TeammateWish;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RegistrationQuestionRound;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundStartWindow;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The pairs and teams one person is in at an event, for their own "Your registration" and the page of their personal link.
 * The others by the name the event's public pages show (GetPublicParticipantNames), nothing of a profile - so there is nothing
 * of a private player to mask. One's own pair or team is whole, also with somebody they blocked - the rule of finished results (HiddenPlayers::sqlExcludeTeam()):
 * they will sit at that table. Nobody else reads it.
 */
readonly final class GetPersonsTeams
{
    public function __construct(
        private Connection $database,
        private GetPublicParticipantNames $getPublicParticipantNames,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, PersonsTeam> round id => theirs, by the rounds' start; one without a name and without anybody else says nothing and is left out
     */
    public function ofPlayer(string $competitionId, string $playerId): array
    {
        return $this->ofPerson($competitionId, 'participant.player_id', $playerId);
    }

    /**
     * Without an account, for whoever holds the personal link
     *
     * @return array<string, PersonsTeam> as above
     */
    public function ofParticipant(string $competitionId, string $participantId): array
    {
        return $this->ofPerson($competitionId, 'participant.id', $participantId);
    }

    /**
     * @param 'participant.id'|'participant.player_id' $column
     *
     * @return array<string, PersonsTeam>
     */
    private function ofPerson(string $competitionId, string $column, string $personId): array
    {
        $hasOfficialData = OfficialResultsGuard::sqlEntryHoldsOfficialData('team');
        $isCurrent = TeammateWishWaits::sqlIsCurrent('wish');
        $nameHidden = GetPublicParticipantNames::sqlIsHidden('person');
        $nameOrder = GetPublicParticipantNames::sqlOrder('person');
        $query = <<<SQL
SELECT event.participant_names,
    round.id AS round_id,
    round.name AS round_name,
    round.generated_name,
    round.category,
    round.team_size,
    round.starts_at,
    round.timezone,
    round.start_time_known,
    round.day_known,
    round.stopwatch_status,
    round.stopwatch_started_at,
    event.location_country_code AS country_code,
    series.location_country_code AS series_country_code,
    {$hasOfficialData} AS has_official_data,
    team.id AS team_id,
    team.name,
    COALESCE(json_agg(json_build_object('name', person.name, 'name_hidden', {$nameHidden}) ORDER BY {$nameOrder}, person.id) FILTER (WHERE person.id IS NOT NULL), '[]') AS mates,
    CASE WHEN event.registration_has_own_questions THEN (
        SELECT json_agg(json_build_object(
            'id', wish.id,
            'name', CASE WHEN wish.asked_by_id = participant.id THEN wish.name END,
            'declined', wish.declined_at IS NOT NULL
        ) ORDER BY wish.asked_at, wish.id)
        FROM competition_team_wish wish
        WHERE wish.team_id = team.id
            AND {$isCurrent}
            AND (wish.declined_at IS NULL OR wish.asked_by_id = participant.id)
    ) END AS wishes
FROM competition_participant participant
INNER JOIN competition event ON event.id = participant.competition_id
LEFT JOIN competition_series series ON series.id = event.series_id
INNER JOIN competition_participant_round own ON own.participant_id = participant.id
INNER JOIN competition_team team ON team.id = own.team_id
INNER JOIN competition_round round ON round.id = own.round_id
LEFT JOIN competition_participant_round mate ON mate.team_id = own.team_id AND mate.id <> own.id
LEFT JOIN competition_participant person ON person.id = mate.participant_id AND person.deleted_at IS NULL
WHERE participant.competition_id = :competitionId
    AND {$column} = :personId
    AND participant.deleted_at IS NULL
GROUP BY event.id, series.id, own.id, team.id, round.id, participant.id
HAVING team.name IS NOT NULL OR COUNT(person.id) > 0
ORDER BY round.starts_at, round.id
SQL;

        /** @var list<array{participant_names: null|string, round_id: string, round_name: string, generated_name: null|string, category: string, team_size: null|int, starts_at: string, timezone: null|string, start_time_known: bool, day_known: bool, stopwatch_status: null|string, stopwatch_started_at: null|string, country_code: null|string, series_country_code: null|string, has_official_data: bool, team_id: string, name: null|string, mates: string, wishes: null|string}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['competitionId' => $competitionId, 'personId' => $personId])
            ->fetchAllAssociative();
        $now = $this->clock->now();
        $teams = [];

        foreach ($rows as $row) {
            $names = $this->getPublicParticipantNames->forEvent($competitionId, $row['participant_names']);
            /** @var list<array{name: string, name_hidden: bool}> $mates */
            $mates = json_decode($row['mates'], true, flags: JSON_THROW_ON_ERROR);
            /** @var list<array{id: string, name: null|string, declined: bool}> $wishes */
            $wishes = json_decode($row['wishes'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $teams[$row['round_id']] = new PersonsTeam(
                $row['team_id'],
                $row['round_name'],
                GeneratedRoundName::fromJson($row['generated_name']),
                $names->teamName($row['name'], $mates),
                $row['name'] ?? '',
                $row['has_official_data'] === false && RoundStartWindow::isAhead(
                    $now,
                    new DateTimeImmutable($row['starts_at']),
                    $row['start_time_known'],
                    $row['day_known'],
                    RoundTimezone::resolve($row['timezone'], $row['country_code'], $row['series_country_code']),
                    $row['stopwatch_status'],
                    $row['stopwatch_started_at'] !== null ? new DateTimeImmutable($row['stopwatch_started_at']) : null,
                ),
                array_map(static fn (array $mate): string => $names->name($mate['name'], $mate['name_hidden']), $mates),
                array_map(static fn (array $wish): TeammateWish => new TeammateWish($wish['id'], $wish['name'], $wish['declined']), $wishes),
                $row['category'] === RoundCategory::Duo->value,
                RegistrationQuestionRound::partnersOf(RoundCategory::from($row['category'])->expectedTeamSize($row['team_size'])),
            );
        }

        return $teams;
    }
}
