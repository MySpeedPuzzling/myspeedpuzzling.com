<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\OwnTeammate;
use SpeedPuzzling\Web\Results\OwnWholeTeam;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;
use SpeedPuzzling\Web\Value\WholeTeamPage;

/**
 * The pairs and teams somebody is in where one person registers the whole one (docs/features/competitions-management/registration.md
 * "One person registers the whole pair or team"), for their own page only: names as they were written down, and who has taken
 * their place. Never a link - it is read for the one person whose window is open (linkOf()).
 */
readonly final class GetOwnWholeTeams
{
    public function __construct(
        private Connection $database,
        private GetRegistrationRounds $getRegistrationRounds,
        private CompetitionRepository $competitionRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, OwnWholeTeam> round id => theirs
     */
    public function ofPlayer(string $competitionId, string $playerId): array
    {
        return $this->ofPerson($competitionId, 'reader.player_id', $playerId);
    }

    /**
     * Without an account, for whoever holds the personal link
     *
     * @return array<string, OwnWholeTeam> as above
     */
    public function ofParticipant(string $competitionId, string $participantId): array
    {
        return $this->ofPerson($competitionId, 'reader.id', $participantId);
    }

    /**
     * @return array<string, OwnWholeTeam> as above, of whoever's page it is
     */
    public function ofPage(WholeTeamPage $page): array
    {
        return match (true) {
            $page->playerId !== null => $this->ofPlayer($page->competitionId, $page->playerId),
            $page->participantId !== null => $this->ofParticipant($page->competitionId, $page->participantId),
            default => [],
        };
    }

    /**
     * The personal link of somebody the reader wrote down (OwnTeammate::$isWrittenDown) - the token only of a row this
     * registration made, and only while nobody took it
     */
    public function linkOf(OwnWholeTeam $team, string $participantId): null|string
    {
        if ($team->isLedByReader() === false) {
            return null;
        }

        $token = $this->database->fetchOne(
            <<<SQL
SELECT person.claim_token
FROM competition_team_registration registration
INNER JOIN competition_team_place place ON place.registration_id = registration.id
INNER JOIN competition_participant person ON person.id = place.participant_id AND person.player_id IS NULL AND person.deleted_at IS NULL
INNER JOIN competition_participant_round entry ON entry.participant_id = person.id AND entry.team_id = registration.team_id
WHERE registration.round_id = :roundId AND registration.captain_id = :captainId AND person.id = :participantId
SQL,
            ['roundId' => $team->roundId, 'captainId' => $team->participantId, 'participantId' => $participantId],
        );

        return is_string($token) ? $token : null;
    }

    /**
     * @param 'reader.id'|'reader.player_id' $column
     *
     * @return array<string, OwnWholeTeam>
     */
    private function ofPerson(string $competitionId, string $column, string $personId): array
    {
        $hasResult = OfficialResultsGuard::sqlEntryHoldsOfficialData('team');
        /** @var list<array{round_id: string, reader_id: string, category: string, is_waiting: bool, name: null|string, places: int, is_paid: bool, has_result: bool, people: null|string, teammates: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    round.id AS round_id,
    reader.id AS reader_id,
    round.category,
    false AS is_waiting,
    team.name,
    registration.places,
    registration.paid_at IS NOT NULL AS is_paid,
    {$hasResult} AS has_result,
    (
        SELECT json_agg(json_build_object(
            'id', person.id,
            'name', person.name,
            'captain', person.id = registration.captain_id,
            'taken', person.player_id IS NOT NULL OR person.source = 'self_joined',
            'account', person.player_id IS NOT NULL,
            'written', person.player_id IS NULL AND place.id IS NOT NULL,
            'picked', COALESCE(place.is_picked, false),
            'corrected', place.name_corrected_at IS NOT NULL OR person.name_deleted_at IS NOT NULL,
            'leads', EXISTS (SELECT 1 FROM competition_team_registration other WHERE other.round_id = round.id AND other.captain_id = person.id)
        ) ORDER BY person.id = reader.id DESC, person.id IS NOT DISTINCT FROM registration.captain_id DESC, entry.id)
        FROM competition_participant_round entry
        INNER JOIN competition_participant person ON person.id = entry.participant_id AND person.deleted_at IS NULL
        LEFT JOIN competition_team_place place ON place.registration_id = registration.id AND place.participant_id = person.id
        WHERE entry.team_id = team.id
    ) AS people,
    NULL AS teammates
FROM competition_participant reader
INNER JOIN competition_participant_round own ON own.participant_id = reader.id
INNER JOIN competition_round round ON round.id = own.round_id AND round.registers_whole_teams
INNER JOIN competition_team team ON team.id = own.team_id
INNER JOIN competition_team_registration registration ON registration.team_id = team.id
WHERE reader.competition_id = :competitionId AND {$column} = :personId AND reader.deleted_at IS NULL
UNION ALL
SELECT round.id, reader.id, round.category, true, registration.team_name, registration.places, false, false, json_build_array(json_build_object(
        'id', reader.id, 'name', reader.name, 'captain', true, 'taken', true, 'account', true, 'written', false, 'picked', false, 'corrected', false, 'leads', true
    )), registration.teammates::text
FROM competition_participant reader
INNER JOIN competition_team_registration registration ON registration.captain_id = reader.id AND registration.team_id IS NULL
INNER JOIN competition_round round ON round.id = registration.round_id AND round.registers_whole_teams
-- Under a place they got by hand the turn only rests
WHERE reader.competition_id = :competitionId AND {$column} = :personId AND reader.deleted_at IS NULL
    AND NOT EXISTS (SELECT 1 FROM competition_participant_round own WHERE own.participant_id = reader.id AND own.round_id = round.id)
SQL,
            ['competitionId' => $competitionId, 'personId' => $personId],
        );

        if ($rows === []) {
            return [];
        }

        $rounds = $this->getRegistrationRounds->ofCompetition($competitionId);
        $competition = $this->competitionRepository->get($competitionId);
        $takesChanges = $competition->takesChangedRegistrationAnswers($this->clock->now());
        $teams = [];

        foreach ($rows as $row) {
            /** @var list<array{id: string, name: string, captain: null|bool, taken: bool, account: bool, written: bool, picked: bool, corrected: bool, leads: bool}> $people */
            $people = json_decode($row['people'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            /** @var list<array{name: string, player?: null|string, picked?: bool}> $teammates */
            $teammates = json_decode($row['teammates'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $round = $rounds[$row['round_id']] ?? null;

            if ($round === null) {
                continue;
            }

            $isAhead = $round->isAhead && $row['has_result'] === false;
            $teams[$row['round_id']] = new OwnWholeTeam(
                round: $round,
                participantId: $row['reader_id'],
                isPair: $row['category'] === 'duo',
                isWaiting: $row['is_waiting'],
                name: $row['name'],
                places: $row['places'],
                isPaid: $row['is_paid'],
                people: [
                    ...array_map(static fn (array $person): OwnTeammate => new OwnTeammate(
                        participantId: $person['id'],
                        name: $person['name'],
                        isReader: $person['id'] === $row['reader_id'],
                        isCaptain: $person['captain'] === true,
                        tookTheirPlace: $person['taken'],
                        isWrittenDown: $person['written'],
                        isPicked: $person['picked'],
                        isNameCorrected: $person['corrected'],
                        mayLookAfterTheTeam: $person['account'] && $person['leads'] === false && $person['id'] !== $row['reader_id'],
                    ), $people),
                    ...array_map(static fn (array $teammate): OwnTeammate => new OwnTeammate(null, $teammate['name'], isPicked: $teammate['picked'] ?? false, pickedPlayerId: $teammate['player'] ?? null), $teammates),
                ],
                isAhead: $isAhead,
                takesChanges: $isAhead && $takesChanges,
                asksForPayment: $competition->entryFeeText !== null || $competition->paymentInstructions !== null,
            );
        }

        return $teams;
    }
}
