<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\PartnerListingRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\GuestRegistrationAddress;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\TeammateLeftNotifications;
use SpeedPuzzling\Web\Services\WholeTeamNotifications;
use SpeedPuzzling\Web\Services\WholeTeams;
use SpeedPuzzling\Web\Value\ParticipantLinkAction;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\PartnerListingClosedReason;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class LeaveCompetitionHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private ClockInterface $clock,
        private OfficialResultsGuard $officialResultsGuard,
        private PartnerListingRepository $partnerListingRepository,
        private PlayerRepository $playerRepository,
        private ParticipantLinks $participantLinks,
        private MessageBusInterface $messageBus,
        private RoundRegistrations $roundRegistrations,
        private GuestRegistrationAddress $guestRegistrationAddress,
        private TeammateLeftNotifications $teammateLeft,
        private WholeTeams $wholeTeams,
        private WholeTeamNotifications $wholeTeamNotifications,
    ) {
    }

    /**
     * What began stays (RoundRegistrations::keepWhatBegan()): then the registration does too, only the rounds ahead are given back
     *
     * @return bool false = "Not me" refused (not a participant of this event linked to the player by the organiser),
     *     nothing changed; true otherwise
     */
    public function __invoke(LeaveCompetition $message): bool
    {
        if ($message->notMeParticipantId !== null) {
            return $this->notMe($message, $message->notMeParticipantId);
        }

        // Every row, not just one — a player who joined twice would otherwise still be going
        $participantIds = $this->getCompetitionParticipants->getPlayerConnections($message->competitionId, $message->playerId);
        $player = $participantIds !== [] ? $this->playerRepository->get($message->playerId) : null;

        $participants = array_map($this->participantRepository->get(...), $participantIds);

        foreach ($participants as $participant) {
            if ($this->roundRegistrations->mayEnd($participant, $message->releasedPayments) === false) {
                throw new RoundRegistrationRefused(RoundRegistrationRefusal::Paid);
            }
        }

        $staysRegistered = false;

        foreach ($participants as $participant) {
            $participantId = $participant->id->toString();

            if ($participant->source === ParticipantSource::SelfJoined && $this->roundRegistrations->keepWhatBegan($participant)) {
                $staysRegistered = true;

                continue;
            }

            if ($participant->source === ParticipantSource::TeamRegistration && $this->givesTheirTeamPlacesUp($participant)) {
                continue;
            }

            // A row holding official results is the organiser's record - the player only lets go of it
            if ($participant->source === ParticipantSource::SelfJoined && $this->officialResultsGuard->participantHasOfficialData($participantId) === false) {
                // Before anything else of theirs ends, or the teams would go on with somebody who is told nothing
                foreach ($this->wholeTeams->nextCaptainsWithout($participant) as [$team, $next]) {
                    $this->roundRegistrations->handTeamOver($team, $next);
                    $this->wholeTeamNotifications->handedOver($team, $participant, $next);
                }

                $this->roundRegistrations->endPayments($participant);
                $this->teammateLeft->leavesTheEvent($participant);
                $participant->softDelete($this->clock->now());
                $this->participantLinks->participantRemoved($participant, $this->clock->now());
                $this->guestRegistrationAddress->forget($participant);
            } else {
                if ($participant->competition->takesRegistrationsByRound()) {
                    // What they registered for themselves is theirs to give back; the organiser's rounds of the row stay, and
                    // so does what they paid for
                    $this->roundRegistrations->releaseOwnChoices($participant, withPayments: false);
                }

                // Not going is no "this is not me" - the player may pick the name again (a refused pair is L2's "Not me")
                $this->participantLinks->unlink($participant, ParticipantLinkAction::Unlinked, $player, $this->clock->now());
            }
        }

        if ($participantIds !== []) {
            // Out of the rounds they were in, or a name without a player: the open online pages of the event read it again
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
        }

        if ($staysRegistered) {
            // A round of theirs began: still going, and still looking for a partner if they did
            return true;
        }

        // Not going any more = not looking for a partner there either (docs/features/partner-finder.md D7)
        $this->partnerListingRepository
            ->findOpenFor($message->competitionId, $message->playerId)
            ?->close(PartnerListingClosedReason::NotGoing, $this->clock->now());

        return true;
    }

    /**
     * They came to the event with a pair or team somebody else registered: each place is free again for that team, and with
     * nothing else at the event they are not on its list any more
     *
     * @return bool false = something of theirs stays, the name is let go of like any other of the organisers' list
     */
    private function givesTheirTeamPlacesUp(CompetitionParticipant $participant): bool
    {
        // What they registered for themselves on it goes first, or it would keep them on the list
        $this->roundRegistrations->releaseOwnChoices($participant, withPayments: false);

        try {
            $entries = $this->wholeTeams->placesGivenTo($participant);
        } catch (WholeTeamRefused) {
            return false;
        }

        $this->teammateLeft->leaves($participant, $entries);
        $this->roundRegistrations->giveTeamPlacesUp($participant, $entries, $this->clock->now());

        return $participant->isDeleted();
    }

    /**
     * "Not me" (participant-linking.md §6.6, D11): the participant the organiser (sheet or import) linked the player to is
     * let go of as `not_me` - a refused pair, so the import never links it again and the player cannot claim it back by
     * themselves; the organiser still can in the sheet. Only that row: the player's other rows stay. A row the player
     * linked themselves, their own self-joined row or somebody else's participant is refused - the event page's
     * "Disconnect" / "Leave" are for those.
     */
    private function notMe(LeaveCompetition $message, string $participantId): bool
    {
        try {
            $participant = $this->participantRepository->get($participantId);
        } catch (CompetitionParticipantNotFound) {
            return false;
        }

        $player = $this->playerRepository->get($message->playerId);

        if (
            $participant->competition->id->toString() !== strtolower($message->competitionId)
            || $participant->isConnectedTo($player) === false
            || $participant->isDeleted()
            || $participant->source === ParticipantSource::SelfJoined
            || $participant->connectedVia?->isThePlayersOwn() === true
        ) {
            return false;
        }

        if ($participant->competition->takesRegistrationsByRound()) {
            // Rounds they chose on it would be second ones of theirs once they register. A paid one stays with the name for
            // the organiser to sort out - nobody asked about the payment here
            $this->roundRegistrations->releaseOwnChoices($participant, withPayments: false);
        }

        $this->participantLinks->unlink($participant, ParticipantLinkAction::NotMe, $player, $this->clock->now());

        // Nothing else links the player to the event any more = not going there either (as Leave)
        $otherRows = array_filter(
            $this->getCompetitionParticipants->getPlayerConnections($message->competitionId, $message->playerId),
            static fn (string $id): bool => $id !== $participant->id->toString(),
        );

        if ($otherRows === []) {
            $this->partnerListingRepository
                ->findOpenFor($message->competitionId, $message->playerId)
                ?->close(PartnerListingClosedReason::NotGoing, $this->clock->now());
        }

        return true;
    }
}
