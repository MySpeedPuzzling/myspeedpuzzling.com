<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantsSheet;

use SpeedPuzzling\Web\Query\GetTeamWishes;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Results\PersonsRounds;
use SpeedPuzzling\Web\Query\GetRoundsUnderAnotherName;
use SpeedPuzzling\Web\Results\RoundsUnderAnotherName;
use SpeedPuzzling\Web\Services\ParticipantImport\SiteSnapshotReader;
use SpeedPuzzling\Web\Services\ParticipantLinking\RoundsGoingAlong;
use SpeedPuzzling\Web\Services\ParticipantsSheet\Plan\SheetPlan;
use SpeedPuzzling\Web\Services\ParticipantsSheet\Plan\SheetPlanRun;
use SpeedPuzzling\Web\Services\RegistrationAnswersForOrganisers;
use SpeedPuzzling\Web\Services\WholeTeamRounds;
use SpeedPuzzling\Web\Value\LinkRequestStatus;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use SpeedPuzzling\Web\Value\SheetChangeOp;

/**
 * What a participants sheet change set would do - read only (DBAL reads, no entity is touched), under the event's lock
 * when the handler calls it: the event as SiteSnapshotReader reads it for the import too, the groups evaluated in order
 * against it (SheetPlanRun), and the net difference written as the import's operations
 * (docs/features/competitions-management/participants-spreadsheet.md §6). A constant number of statements for any
 * number of groups (one more for the event's link requests).
 */
readonly final class SheetChangesPlanner
{
    public function __construct(
        private SiteSnapshotReader $siteSnapshotReader,
        private Connection $database,
        private RegistrationAnswersForOrganisers $registrationAnswers,
        private GetRoundRegistrations $getRoundRegistrations,
        private GetRoundsUnderAnotherName $getRoundsUnderAnotherName,
        private RoundsGoingAlong $roundsGoingAlong,
        private GetTeamWishes $getTeamWishes,
        private WholeTeamRounds $wholeTeamRounds,
    ) {
    }

    /**
     * @param list<SheetChangeGroup> $groups
     * @param string $stateVersion GetParticipantsSheetVersion, read by the caller before this
     *
     * @throws CompetitionNotFound
     */
    public function plan(string $competitionId, array $groups, string $stateVersion): SheetPlan
    {
        // Read here, under the event's lock - never from an entity loaded before it (the controller's, the identity
        // map's): an organiser switching management on or off meanwhile decides whether a restore keeps the waitlist
        $registration = $this->database->fetchAssociative(
            'SELECT registration_managed, registration_managed AND registration_by_round AS by_round FROM competition WHERE id = :competitionId',
            ['competitionId' => $competitionId],
        );

        if ($registration === false) {
            throw new CompetitionNotFound();
        }

        $playerIds = [];
        $newParticipantIds = [];
        $teamIds = [];
        $requestIds = [];
        $namesAnswers = false;
        $namesWishes = false;
        $namesTeamSizes = false;

        foreach ($groups as $group) {
            foreach ($group->changes as $change) {
                if ($change->requestId !== null) {
                    $requestIds[$change->requestId] = true;
                }

                $namesWishes = $namesWishes || $change->op === SheetChangeOp::TeamWish;
                $namesTeamSizes = $namesTeamSizes || $change->op === SheetChangeOp::TeamSize;
                $namesAnswers = $namesAnswers || $change->op === SheetChangeOp::Answer;

                if ($change->op === SheetChangeOp::Player && is_string($change->to)) {
                    $playerIds[$change->to] = true;
                }

                if ($change->op === SheetChangeOp::NewParticipant && $change->id !== null) {
                    $newParticipantIds[$change->id] = true;
                }

                if ($change->op === SheetChangeOp::NewTeam && $change->id !== null) {
                    $teamIds[$change->id] = true;
                }

                if ($change->teamId !== null) {
                    $teamIds[$change->teamId] = true;
                }

                foreach ([$change->from, $change->to] as $place) {
                    if ($change->op === SheetChangeOp::Place && is_string($place) && SheetChange::teamOfPlace($place) !== null) {
                        $teamIds[(string) SheetChange::teamOfPlace($place)] = true;
                    }
                }
            }
        }

        $site = $this->siteSnapshotReader->read($competitionId, array_keys($playerIds), $stateVersion);

        // Four statements more, only for a change of an answer
        $ownAnswers = $namesAnswers ? $this->registrationAnswers->atEvent($competitionId) : null;
        $waitsIn = $ownAnswers?->choosesRounds === true
            ? array_map(static fn (PersonsRounds $rounds): array => array_keys($rounds->waits()), $this->getRoundRegistrations->ofCompetition($competitionId))
            : [];

        $participantIdsOfEvent = array_fill_keys(array_column($site->participants, 'id'), true);

        $run = new SheetPlanRun(
            site: $site,
            registrationManaged: $registration['registration_managed'] === true,
            registrationByRound: $registration['by_round'] === true,
            // Ids of other events: a new row with one of them is refused, never taken over (id_taken); a pair/team of
            // another event is refused, one that does not exist at all was deleted already (deleteTeam: unchanged)
            foreignParticipantIds: $this->existing('competition_participant', array_keys(array_diff_key($newParticipantIds, $participantIdsOfEvent))),
            foreignTeamIds: $this->existing('competition_team', array_keys(array_diff_key($teamIds, $site->teams))),
            requests: $this->withWhatGoesAlong($competitionId, $this->requests($competitionId, array_keys($requestIds)), $playerIds),
            ownAnswers: $ownAnswers,
            waitsIn: $waitsIn,
            roundsOfWholeTeams: $namesTeamSizes ? $this->wholeTeamRounds->lockedAt($competitionId) : [],
            askedFor: $namesWishes ? $this->getTeamWishes->atEvent($competitionId) : [],
        );

        return $run->run($groups);
    }

    /**
     * What an approval does with the rounds of the claimant's other rows (RoundsGoingAlong) - read only for the players these
     * changes link
     *
     * @param array<string, array{participantId: string, playerId: string, status: string, releasesOwnRegistration: bool}> $requests
     * @param array<string, true> $playerIds
     *
     * @return array<string, array{participantId: string, playerId: string, status: string, releasesOwnRegistration: bool, goingAlong: array<string, string>, leavesAPayment: bool}>
     */
    private function withWhatGoesAlong(string $competitionId, array $requests, array $playerIds): array
    {
        $playerIds = array_change_key_case($playerIds);
        $claimants = array_values(array_unique(array_filter(array_column($requests, 'playerId'), static fn (string $playerId): bool => isset($playerIds[$playerId]))));
        $rounds = $this->getRoundsUnderAnotherName->ofPlayers($competitionId, $claimants);

        return array_map(function (array $request) use ($competitionId, $rounds, $playerIds): array {
            $theirs = $rounds[$request['playerId']] ?? new RoundsUnderAnotherName();
            $goingAlong = [];

            foreach ($theirs->goingAlong as $round) {
                $goingAlong[(string) $round->entryId] = $round->roundId;
            }

            return [
                ...$request,
                'goingAlong' => $goingAlong,
                'leavesAPayment' => isset($playerIds[$request['playerId']])
                    && $request['releasesOwnRegistration'] === false
                    && $this->roundsGoingAlong->leavesAPaymentBehind($competitionId, $request['playerId'], $request['participantId'], $theirs),
            ];
        }, $requests);
    }

    /**
     * The event's pending link requests and the ones the changes name (participant-linking.md §5.3) - one statement. A
     * request of another event is not read: the change naming it is refused (request_not_found).
     *
     * @param list<string> $requestIds
     * @return array<string, array{participantId: string, playerId: string, status: string, releasesOwnRegistration: bool}>
     */
    private function requests(string $competitionId, array $requestIds): array
    {
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT id, participant_id, player_id, status, releases_own_registration
FROM participant_link_request
WHERE competition_id = :competitionId
    AND (status = :pending OR id IN (:ids))
ORDER BY created_at, id
SQL,
            [
                'competitionId' => $competitionId,
                'pending' => LinkRequestStatus::Pending->value,
                // An empty IN () is no valid SQL - the nil id matches nothing
                'ids' => $requestIds !== [] ? $requestIds : ['00000000-0000-0000-0000-000000000000'],
            ],
            ['ids' => ArrayParameterType::STRING],
        );

        $requests = [];
        foreach ($rows as $row) {
            /** @var array{id: string, participant_id: string, player_id: string, status: string, releases_own_registration: bool} $row */
            $requests[strtolower($row['id'])] = [
                'participantId' => strtolower($row['participant_id']),
                'playerId' => strtolower($row['player_id']),
                'status' => $row['status'],
                'releasesOwnRegistration' => $row['releases_own_registration'],
            ];
        }

        return $requests;
    }

    /**
     * @param list<string> $ids
     * @return array<string, true>
     */
    private function existing(string $table, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<string> $found */
        $found = $this->database->fetchFirstColumn(
            // The table name is one of two constants above, never input
            "SELECT id FROM {$table} WHERE id IN (:ids)",
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_fill_keys(array_map('strtolower', $found), true);
    }
}
