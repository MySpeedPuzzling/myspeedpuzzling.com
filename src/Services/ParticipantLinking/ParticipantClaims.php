<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantLinking;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetRefusedParticipantLinks;
use SpeedPuzzling\Web\Query\GetRoundsUnderAnotherName;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Value\ClaimOutcome;
use SpeedPuzzling\Web\Value\LinkRequestKind;
use SpeedPuzzling\Web\Value\ParticipantClaimPolicy;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The one policy decision of a claim - a player saying "this participant is me" from a name, without proof
 * (docs/features/competitions-management/participant-linking.md §5.1, D2, D3, D11, D13). Used by JoinCompetition's pick
 * and ClaimParticipant; called under CompetitionParticipantsLock by handlers that checked the event is publicly visible.
 *
 * Checked in this order, everything before the first change (the rolled-back-handler rule):
 * removed / another event's participant → not_available; linked to this player → already_yours; a refused pair or the
 * player's 3 refusals here → ask_organiser; other rounds would be given back than the page said → rounds_changed; the player's own paid registration would go without their yes →
 * release_not_confirmed; linked to another player → a dispute request; policy `open` → the player's other rows let go of
 * (CompetitionSelfJoin's rules) and linked (`claim`); policy `approval`, or a row registered without an account → a request (released at approval, R1).
 */
readonly final class ParticipantClaims
{
    public function __construct(
        private ParticipantLinks $participantLinks,
        private GetRefusedParticipantLinks $getRefusedParticipantLinks,
        private CompetitionSelfJoin $competitionSelfJoin,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
        private GuestRegistrationRepository $guestRegistrationRepository,
        private GetRoundsUnderAnotherName $getRoundsUnderAnotherName,
        private RoundsGoingAlong $roundsGoingAlong,
    ) {
    }

    /**
     * @param null|list<string> $toldRoundIds the rounds the page said they give back, null = it said nothing of them
     */
    public function claim(
        Competition $competition,
        Player $player,
        CompetitionParticipant $participant,
        bool $releasesOwnRegistration,
        null|array $toldRoundIds = null,
    ): ClaimOutcome {
        if ($participant->competition->id->equals($competition->id) === false || $participant->isDeleted()) {
            return ClaimOutcome::NotAvailable;
        }

        if ($participant->isConnectedTo($player)) {
            return ClaimOutcome::AlreadyYours;
        }

        // Hidden from the public (hidden-names.md): nobody finds out whose name it is by asking for it - the organisers' own
        // link still connects the person
        if ($participant->nameHiddenAt !== null) {
            return ClaimOutcome::AskOrganiser;
        }

        $competitionId = $competition->id->toString();
        $refusals = $this->getRefusedParticipantLinks->forClaim($competitionId, $participant->id->toString(), $player->id->toString());

        if ($refusals['refusedPair'] || $refusals['organiserRefusals'] >= GetRefusedParticipantLinks::REFUSALS_UNTIL_NO_MORE_CLAIMS) {
            return ClaimOutcome::AskOrganiser;
        }

        $rounds = $this->getRoundsUnderAnotherName->ofPlayer($competitionId, $player->id->toString());

        if ($rounds->isWhatWasTold($toldRoundIds) === false) {
            return ClaimOutcome::RoundsChanged;
        }

        if ($releasesOwnRegistration === false && $this->roundsGoingAlong->leavesAPaymentBehind($competitionId, $player->id->toString(), $participant->id->toString(), $rounds)) {
            return ClaimOutcome::ReleaseNotConfirmed;
        }

        $now = $this->clock->now();

        if ($participant->player !== null) {
            $this->participantLinks->request($participant, $player, LinkRequestKind::Dispute, $releasesOwnRegistration, $now);

            return ClaimOutcome::DisputeSent;
        }

        // Somebody confirmed this registration by e-mail (registration.md "Without an account"): a name alone never takes it
        // over, whatever the policy - its own link connects it at once (ClaimParticipantByToken)
        $isGuests = $this->guestRegistrationRepository->findOfParticipant($participant->id->toString()) !== null;

        if ($isGuests || $competition->participantClaimPolicy() === ParticipantClaimPolicy::Approval) {
            $this->participantLinks->request($participant, $player, LinkRequestKind::Claim, $releasesOwnRegistration, $now);

            return ClaimOutcome::Requested;
        }

        $this->competitionSelfJoin->releaseOtherParticipants($competitionId, $player, keep: $participant);
        $this->participantLinks->link($participant, $player, ParticipantLinkMethod::Claim, $player, $now);
        // Their name may be another now, and their account one of a pair with a solve recorded in advance (AdvanceCameraOff)
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($competitionId), [new DispatchAfterCurrentBusStamp()]);

        return ClaimOutcome::Linked;
    }
}
