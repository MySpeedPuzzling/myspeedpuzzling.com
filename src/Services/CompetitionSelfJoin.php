<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\GetRoundsUnderAnotherName;
use SpeedPuzzling\Web\Query\GetTimeProposals;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Services\ParticipantLinking\RoundsGoingAlong;
use SpeedPuzzling\Web\Value\ParticipantLinkAction;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;

/**
 * The one implementation of "the player's own row of an event" (docs/features/competitions-management/participants.md):
 * JoinCompetitionHandler's "I'm going" and the partner finder's going-in-the-same-step (PartnerFinderAttendance) both
 * take the row here. Callers run under CompetitionParticipantsLock (SerializedByLock) and decide the registration status
 * of a managed event themselves, between takeOwnRow() and handOwnLink().
 */
readonly final class CompetitionSelfJoin
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private Connection $database,
        private ClockInterface $clock,
        private OfficialResultsGuard $officialResultsGuard,
        private OnlinePersonalLinks $onlinePersonalLinks,
        private ParticipantLinks $participantLinks,
        private RoundRegistrations $roundRegistrations,
        private GuestRegistrationAddress $guestRegistrationAddress,
        private GetRoundsUnderAnotherName $getRoundsUnderAnotherName,
        private RoundsGoingAlong $roundsGoingAlong,
        private TeammateLeftNotifications $teammateLeft,
    ) {
    }

    /**
     * Revives the player's soft-deleted self-joined row or creates one - "not on the list": whatever organiser's row the
     * player was connected to is not them and is let go of. A new row's link records how it was made: "I'm going"
     * (`self_join`, every caller from before the join link) or the event's join link (`join_link`, JoinOnlineRound) - a
     * revived row is a rejoin either way.
     */
    public function takeOwnRow(Competition $competition, Player $player, ParticipantLinkMethod $via = ParticipantLinkMethod::SelfJoin): CompetitionParticipant
    {
        $competitionId = $competition->id->toString();

        $letGo = $this->releaseOtherParticipants($competitionId, $player, keep: null);

        $existingId = $this->findSoftDeletedSelfJoin($competitionId, $player->id->toString());

        if ($existingId !== null) {
            $participant = $this->participantRepository->get($existingId);
            $participant->restore();
            $this->participantLinks->rejoin($participant, $player, $this->clock->now());

            if ($competition->takesRegistrationsByRound()) {
                // The places were given up with the registration - somebody else may hold them now. A payment nobody said yes to
                // losing (the organiser removed them) is still theirs
                $this->roundRegistrations->forgetEarlierPlaces($participant);
            } elseif ($competition->registrationManaged) {
                // What they asked for before the choice was switched off went with the registration
                $this->roundRegistrations->forgetEarlierRegistrations($participant);
            }

            if ($competition->registrationManaged === false) {
                // Left the waitlist while the event managed registration - it no longer does, so they are going
                $participant->leaveWaitlistOfUnmanagedEvent();
            }

            $this->takeChoicesAlong($letGo, $participant);

            return $participant;
        }

        $participant = new CompetitionParticipant(
            id: Uuid::uuid7(),
            name: $player->name ?? $player->code,
            country: $player->country,
            competition: $competition,
            source: ParticipantSource::SelfJoined,
        );

        $this->participantRepository->save($participant);
        $this->participantLinks->link($participant, $player, $via, $player, $this->clock->now());
        $this->takeChoicesAlong($letGo, $participant);

        return $participant;
    }

    /**
     * Rounds the player chose themselves on a name they let go of (registration.md "Per round") go on with their new row -
     * who gives them up says so before (ChooseRegistrationRounds)
     *
     * @param list<CompetitionParticipant> $letGo
     */
    private function takeChoicesAlong(array $letGo, CompetitionParticipant $participant): void
    {
        foreach ($participant->competition->takesRegistrationsByRound() ? $letGo : [] as $row) {
            $this->roundRegistrations->moveOwnChoices($row, $participant);
        }
    }

    /**
     * The row is the player's own (unlike one picked from the organiser's list): the event page may hand them its
     * personal link - given right away when a round of the event uses online timing, while they are going
     * (docs/features/online-competitions/README.md §5.4). Call after the registration status is set.
     */
    public function handOwnLink(CompetitionParticipant $participant): void
    {
        $now = $this->clock->now();
        $participant->confirmOnlineLink($now);
        $this->onlinePersonalLinks->giveOwnLink($participant, $now);
    }

    /**
     * A self-joined row is the player's own and goes away; an organizer's row stays on their list. When they take over
     * another name, their places in rounds that have begun go along first (RoundsGoingAlong).
     *
     * Never removed, only unlinked: a row holding official results, a row whose phone has joined an online round (an
     * online entry - its clock, events and any time not yet confirmed stay for the organiser's review), and a row whose
     * time, sent to the judge, waits for a yes (a time proposal: the judge's list has no removed people). With
     * $keepRowsInUse (accepting a team request, join-link.md "As built: Stream C") also a row that is entered in a round
     * or holds a personal link - its entries, its team and the link stay as they are. Without it (the claim flows) such
     * a row is the player's duplicate of the row they claim and still goes.
     *
     * @return list<CompetitionParticipant> the rows that stay on the organiser's list, not theirs any more
     */
    public function releaseOtherParticipants(string $competitionId, Player $player, null|CompetitionParticipant $keep, bool $keepRowsInUse = false): array
    {
        $connections = $this->getCompetitionParticipants->getPlayerConnections($competitionId, $player->id->toString());
        $letGo = [];
        // A claim: what has begun goes along. Elsewhere rows in use stay as they are
        $goingAlong = $keep !== null && $keepRowsInUse === false ? $this->getRoundsUnderAnotherName->ofPlayer($competitionId, $player->id->toString())->goingAlong : [];

        foreach ($connections as $participantId) {
            if ($keep !== null && $keep->id->toString() === $participantId) {
                continue;
            }

            $participant = $this->participantRepository->get($participantId);
            $isByRound = $participant->competition->takesRegistrationsByRound();

            if ($keep !== null) {
                $this->roundsGoingAlong->take($participant, $keep, $goingAlong);
            }

            if ($isByRound && $keep !== null && $keepRowsInUse) {
                // Nobody asked them to give up a round: what they chose goes on with the row they go on with
                $this->roundRegistrations->moveOwnChoices($participant, $keep);
            }

            // They answered it for the event, not for this row
            $keep?->takeRegistrationAnswersOf($participant);

            // A row holding official results, an online round's record or a time that waits is the organiser's - the player
            // only lets go of it
            $inUse = $this->hasOnlineEntry($participantId)
                || $this->hasWaitingTime($participantId)
                || ($keepRowsInUse && ($participant->onlineToken !== null || $this->isEntered($participantId)));

            if ($inUse === false && $participant->source === ParticipantSource::SelfJoined && $this->officialResultsGuard->participantHasOfficialData($participantId) === false) {
                // They said yes to it before (`release_paid` of the claim flows), or it went on with the other row
                $this->roundRegistrations->endPayments($participant);
                $this->teammateLeft->leavesTheEvent($participant);
                $participant->softDelete($this->clock->now());
                $this->participantLinks->participantRemoved($participant, $this->clock->now());
                $this->guestRegistrationAddress->forget($participant);
            } else {
                if ($isByRound && $keep !== null) {
                    // Nobody's any more: a place or a turn they chose on it would be a second one of theirs
                    $this->roundRegistrations->releaseOwnChoices($participant, withPayments: true);
                }

                $this->participantLinks->unlink($participant, ParticipantLinkAction::Unlinked, $player, $this->clock->now());
                $letGo[] = $participant;
            }
        }

        return $letGo;
    }

    /**
     * Whether the player is entered in the round through a live row of theirs (one linked to them) other than $except
     */
    public function isPlayerEnteredInRound(string $playerId, string $roundId, null|string $exceptParticipantId = null): bool
    {
        $query = <<<SQL
SELECT EXISTS (
    SELECT 1
    FROM competition_participant participant
    INNER JOIN competition_participant_round entry ON entry.participant_id = participant.id
    WHERE participant.player_id = :playerId
    AND participant.deleted_at IS NULL
    AND entry.round_id = :roundId
    AND (CAST(:exceptId AS uuid) IS NULL OR participant.id <> CAST(:exceptId AS uuid))
)
SQL;

        return (bool) $this->database->fetchOne($query, [
            'playerId' => $playerId,
            'roundId' => $roundId,
            'exceptId' => $exceptParticipantId,
        ]);
    }

    /**
     * Whether a live row of the player at the event other than $except is on a team (a member or its captain)
     */
    public function isPlayerOnATeamAt(string $competitionId, string $playerId, string $exceptParticipantId): bool
    {
        $query = <<<SQL
SELECT EXISTS (
    SELECT 1
    FROM competition_participant participant
    INNER JOIN competition_participant_round entry ON entry.participant_id = participant.id
    WHERE participant.player_id = :playerId
    AND participant.competition_id = :competitionId
    AND participant.deleted_at IS NULL
    AND entry.team_id IS NOT NULL
    AND participant.id <> :exceptId
)
SQL;

        return (bool) $this->database->fetchOne($query, [
            'playerId' => $playerId,
            'competitionId' => $competitionId,
            'exceptId' => $exceptParticipantId,
        ]);
    }

    /**
     * The rounds whose entry the player's removed registration keeps - a result or an online record is the organiser's
     * (RoundRegistrations::forgetEarlierPlaces()). Registering again, they are back in them.
     *
     * @return list<string>
     */
    public function roundsKeptByARecord(string $competitionId, string $playerId): array
    {
        $removedId = $this->findSoftDeletedSelfJoin($competitionId, $playerId);

        if ($removedId === null) {
            return [];
        }

        $holdsOfficialData = OfficialResultsGuard::sqlEntryHoldsOfficialData('entry');

        /** @var list<string> $roundIds */
        $roundIds = $this->database->fetchFirstColumn(
            <<<SQL
SELECT entry.round_id
FROM competition_participant_round entry
WHERE entry.participant_id = :id
    AND ({$holdsOfficialData} OR EXISTS (SELECT 1 FROM online_entry oe WHERE oe.entry_id = entry.id))
SQL,
            ['id' => $removedId],
        );

        return $roundIds;
    }

    private function hasOnlineEntry(string $participantId): bool
    {
        return (bool) $this->database->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM online_entry oe INNER JOIN competition_participant_round entry ON entry.id = oe.entry_id WHERE entry.participant_id = :id)',
            ['id' => $participantId],
        );
    }

    private function hasWaitingTime(string $participantId): bool
    {
        $waits = GetTimeProposals::sqlWaitsForEntry('entry');

        return (bool) $this->database->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM competition_participant_round entry WHERE entry.participant_id = :id AND {$waits})",
            ['id' => $participantId],
        );
    }

    /**
     * Whether the row is entered in any round
     */
    public function isEntered(string $participantId): bool
    {
        return (bool) $this->database->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM competition_participant_round WHERE participant_id = :id)',
            ['id' => $participantId],
        );
    }

    private function findSoftDeletedSelfJoin(string $competitionId, string $playerId): null|string
    {
        $query = <<<SQL
SELECT id FROM competition_participant
WHERE competition_id = :competitionId
AND player_id = :playerId
AND deleted_at IS NOT NULL
AND source = :source
LIMIT 1
SQL;

        /** @var false|string $result */
        $result = $this->database->executeQuery($query, [
            'competitionId' => $competitionId,
            'playerId' => $playerId,
            'source' => ParticipantSource::SelfJoined->value,
        ])->fetchOne();

        return $result !== false ? $result : null;
    }
}
