<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\ChangeGuestRegistration;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Results\RoundChoicePlacement;
use SpeedPuzzling\Web\Results\RoundChoicePlan;
use SpeedPuzzling\Web\Services\CompetitionRegistrationMailer;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Services\GuestRegistrationAccess;
use SpeedPuzzling\Web\Services\RegistrationOwnQuestions;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\WholeTeams;
use SpeedPuzzling\Web\Value\GuestRegistrationRefusal;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * ChooseRegistrationRoundsHandler for somebody without an account. The last round given back cancels the registration
 * (CancelGuestRegistration) - only on an explicit yes. The name is RenameGuestRegistration's: one the organiser wrote must
 * never stand in the way of a round.
 */
#[AsMessageHandler]
readonly final class ChangeGuestRegistrationHandler
{
    public function __construct(
        private GuestRegistrationRepository $guestRegistrationRepository,
        private GuestRegistrationAccess $access,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private RoundRegistrations $roundRegistrations,
        private OnlinePersonalLinks $onlinePersonalLinks,
        private CompetitionRegistrationMailer $registrationMailer,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private GetRoundRegistrations $getRoundRegistrations,
        private RegistrationOwnQuestions $ownQuestions,
        private WholeTeams $wholeTeams,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws GuestRegistrationNotFound
     * @throws GuestRegistrationRefused
     * @throws RegistrationAnswersMissing
     * @throws RegistrationNotOpen
     * @throws RoundRegistrationRefused
     */
    public function __invoke(ChangeGuestRegistration $message): RoundChoicePlan
    {
        if ($this->isCompetitionPubliclyVisible->check($message->competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $registration = $this->guestRegistrationRepository->get($message->registrationId);
        $competition = $registration->competition;

        if ($competition->id->toString() !== strtolower($message->competitionId)) {
            throw new GuestRegistrationNotFound();
        }

        $participant = $this->access->participantToChange($registration);
        $now = $this->clock->now();

        if ($competition->takesRegistrationsByRound() === false) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::NotByRound);
        }

        $sentTeams = $this->wholeTeams->readAll($competition, $message->addRoundIds, $message->teams, null);
        $plan = $this->roundRegistrations->plan($competition, $participant, $message->addRoundIds, $message->cancelRoundIds, $message->divisionId, $now, $message->releasedPayments, teams: $sentTeams->teams);

        if ($plan->leavesNothing()) {
            if ($message->mayEnd === false) {
                throw new GuestRegistrationRefused(GuestRegistrationRefusal::EndsRegistration);
            }

            $this->roundRegistrations->cancelTeams($participant, $plan, $now);
            $this->messageBus->dispatch(new CancelGuestRegistration($message->competitionId, $message->registrationId, $message->releasedPayments));

            return $plan;
        }

        // As in ChooseRegistrationRoundsHandler: what comes with a round that is new to them
        $heldRoundIds = $competition->asksOwnRegistrationQuestions()
            ? array_keys($this->getRoundRegistrations->ofParticipant($message->competitionId, $participant->id->toString())->rounds)
            : [];
        $asked = $this->ownQuestions->askedOf(
            $competition,
            array_map(static fn (RoundChoicePlacement $placement): string => $placement->round->id, $plan->added),
            $participant,
            $heldRoundIds === [],
            $heldRoundIds,
        );
        $own = $this->ownQuestions->read($competition, $asked, $message->ownAnswers);

        $teamRefusals = array_intersect_key($sentTeams->refusals, array_flip(array_map(static fn (RoundChoicePlacement $placement): string => $placement->round->id, $plan->added)));

        if ($own->refusals !== [] || $teamRefusals !== []) {
            throw new RegistrationAnswersMissing([], $own->refusals, $teamRefusals);
        }

        // Everything is decided - from here on, the writes
        $this->ownQuestions->keep($participant, $asked, $own->answers, $now);
        $wasGoing = $participant->isGoing();
        $this->roundRegistrations->apply($participant, $plan, $now);

        if ($wasGoing === false) {
            $this->onlinePersonalLinks->giveGuestLink($participant, $now);
        }

        if ($plan->added !== []) {
            $this->registrationMailer->sendRounds($participant, $plan, $this->roundRegistrations->owes($participant), $registration);
        }

        if ($plan->placed() !== [] || $plan->cancelledRoundIds !== []) {
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
        }

        return $plan;
    }
}
