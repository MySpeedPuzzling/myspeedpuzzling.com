<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Services\GuestRegistrationAccess;
use SpeedPuzzling\Web\Services\GuestRegistrationAddress;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\TeammateLeftNotifications;
use SpeedPuzzling\Web\Services\WholeTeamNotifications;
use SpeedPuzzling\Web\Services\WholeTeams;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The person is removed from the event like a player who leaves it (LeaveCompetitionHandler) - the organiser keeps the
 * record of a payment - and the address is gone, here and on the participant.
 */
#[AsMessageHandler]
readonly final class CancelGuestRegistrationHandler
{
    public function __construct(
        private GuestRegistrationRepository $guestRegistrationRepository,
        private RoundRegistrations $roundRegistrations,
        private GuestRegistrationAddress $address,
        private GuestRegistrationAccess $access,
        private ParticipantLinks $participantLinks,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private TeammateLeftNotifications $teammateLeft,
        private WholeTeams $wholeTeams,
        private WholeTeamNotifications $wholeTeamNotifications,
    ) {
    }

    /**
     * @throws GuestRegistrationNotFound
     * @throws GuestRegistrationRefused
     * @throws RoundRegistrationRefused
     */
    public function __invoke(CancelGuestRegistration $message): void
    {
        $registration = $this->guestRegistrationRepository->get($message->registrationId);

        if ($registration->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new GuestRegistrationNotFound();
        }

        if ($registration->isConfirmed() === false) {
            // "This was not me" - nothing else of the event ever knew
            $this->guestRegistrationRepository->delete($registration);

            return;
        }

        $participant = $this->access->participantToChange($registration);

        if ($this->roundRegistrations->mayEnd($participant, $message->releasedPayments) === false) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::Paid);
        }

        if ($this->roundRegistrations->keepWhatBegan($participant)) {
            // A round of theirs began: the registration and its link stay
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);

            return;
        }

        $now = $this->clock->now();

        // Before anything else of theirs ends, or the teams would go on with somebody who is told nothing
        foreach ($this->wholeTeams->nextCaptainsWithout($participant) as [$team, $next]) {
            $this->roundRegistrations->handTeamOver($team, $next);
            $this->wholeTeamNotifications->handedOver($team, $participant, $next);
        }

        $this->roundRegistrations->endPayments($participant);
        $this->teammateLeft->leavesTheEvent($participant);
        $participant->softDelete($now);
        $this->participantLinks->participantRemoved($participant, $now);
        $this->address->forget($participant);
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
    }
}
