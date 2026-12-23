<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionJoinInviteNotAvailable;
use SpeedPuzzling\Web\Exceptions\CompetitionJoinInviteNotFound;
use SpeedPuzzling\Web\Message\AnswerCompetitionJoinInvite;
use SpeedPuzzling\Web\Query\GetRefusedParticipantLinks;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\CompetitionJoinInviteRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\ParticipantLinkRequestRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\JoinInviteAnswer;
use SpeedPuzzling\Web\Value\LinkRequestKind;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The picked player answers a co-puzzler pick (docs/features/online-competitions/join-link.md D5, §3.4 "Accepting a
 * pick"). Only the picked player, only while the invite waits, only while its member row is on the event's list - and
 * never across a block either way (the neutral CompetitionJoinInviteNotAvailable: nobody can tell a block apart).
 * Accept is refused while the player is entered in this round or on a team at the event (alreadyInRound); else it
 * links the player to the member row (`join_invite`) and lets go of their other rows at the event by CompetitionSelfJoin's
 * rules - except that a row entered in a round or holding a personal link is only unlinked, never removed. Decline keeps the name. Everything checked before the first change.
 *
 * **Somebody else has come to the place** (a host let a guest in as it at the online venue, venue-parts.md §9): a yes would make
 * one participant of two people and the guest's result the account's. It links nobody then: it becomes a claim the organiser
 * decides on the participants sheet, the invite stays open - approved = linked there, declined = the page says so from then on.
 * A no after such a yes takes the claim back.
 */
#[AsMessageHandler]
readonly final class AnswerCompetitionJoinInviteHandler
{
    public function __construct(
        private CompetitionJoinInviteRepository $joinInviteRepository,
        private PlayerRepository $playerRepository,
        private GetUserBlocks $getUserBlocks,
        private CompetitionSelfJoin $competitionSelfJoin,
        private ParticipantLinks $participantLinks,
        private OnlineCheckInRequestRepository $checkInRequestRepository,
        private GetRefusedParticipantLinks $getRefusedParticipantLinks,
        private ParticipantLinkRequestRepository $linkRequestRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private RoundRegistrations $roundRegistrations,
    ) {
    }

    /**
     * @return bool false: nobody is linked yet, the organiser decides
     *
     * @throws CompetitionJoinInviteNotFound not the player's invite, or not of this event
     * @throws CompetitionJoinInviteNotAvailable
     */
    public function __invoke(AnswerCompetitionJoinInvite $message): bool
    {
        $invite = $this->joinInviteRepository->get($message->inviteId);
        $memberRound = $invite->participantRound;
        $member = $memberRound->participant;
        $competition = $member->competition;

        if ($invite->invitedPlayer->id->toString() !== $message->playerId || $competition->id->toString() !== $message->competitionId) {
            throw new CompetitionJoinInviteNotFound();
        }

        if ($invite->isAnswered() || $member->isDeleted()) {
            throw new CompetitionJoinInviteNotAvailable();
        }

        $now = $this->clock->now();

        if ($message->accept === false) {
            $invite->answer(JoinInviteAnswer::Declined, $now);

            // Their yes of before waits for the organiser: nobody may approve it any more
            foreach ($this->linkRequestRepository->pendingOfParticipant($member) as $request) {
                if ($request->player->id->toString() === $message->playerId) {
                    $this->participantLinks->withdraw($request, $now);
                }
            }

            return true;
        }

        $player = $this->playerRepository->get($message->playerId);
        $inviter = $invite->invitedByPlayer;

        if ($inviter !== null && $this->getUserBlocks->blockedEitherWay($message->playerId, [$inviter->id->toString()]) !== []) {
            throw new CompetitionJoinInviteNotAvailable();
        }

        // Somebody else holds the row meanwhile (the organiser linked another person, a claim link was used)
        if ($member->player !== null && $member->isConnectedTo($player) === false) {
            throw new CompetitionJoinInviteNotAvailable();
        }

        // Already entered in this round, or on a team at the event: accepting would double-enter them or take their
        // own entry, team or captaincy away - refused before anything changes
        if (
            $this->competitionSelfJoin->isPlayerEnteredInRound($message->playerId, $memberRound->round->id->toString(), exceptParticipantId: $member->id->toString())
            || $this->competitionSelfJoin->isPlayerOnATeamAt($competition->id->toString(), $message->playerId, $member->id->toString())
        ) {
            throw new CompetitionJoinInviteNotAvailable(alreadyInRound: true);
        }

        if ($member->player === null && $this->checkInRequestRepository->hasSomebodyElseIn($member->id->toString(), $player->id->toString())) {
            if ($this->getRefusedParticipantLinks->forClaim($competition->id->toString(), $member->id->toString(), $player->id->toString())['refusedPair']) {
                throw new CompetitionJoinInviteNotAvailable();
            }

            $this->participantLinks->request($member, $player, LinkRequestKind::Claim, releasesOwnRegistration: false, now: $now);

            return false;
        }

        $invite->answer(JoinInviteAnswer::Accepted, $now);
        // A row entered in a round or holding a personal link is only unlinked, never removed
        $this->competitionSelfJoin->releaseOtherParticipants($competition->id->toString(), $player, keep: $member, keepRowsInUse: true);
        $this->participantLinks->link($member, $player, ParticipantLinkMethod::JoinInvite, $player, $now);
        // In the round now, by this row: a wait for it on another row of theirs is over
        $this->roundRegistrations->entriesMade($memberRound);
        // The partner's name may be another now, and rows they let go of may leave a round: the event's open online pages
        // read again (after the commit - nothing for an event without online timing)
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($competition->id->toString(), boardToo: true), [new DispatchAfterCurrentBusStamp()]);

        return true;
    }
}
