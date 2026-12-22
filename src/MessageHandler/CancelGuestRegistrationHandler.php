<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRoundRegistration;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Repository\CompetitionRoundRegistrationRepository;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Services\GuestRegistrationAccess;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Value\GuestRegistrationRefusal;
use SpeedPuzzling\Web\Value\RegistrationStatus;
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
        private CompetitionRoundRegistrationRepository $roundRegistrationRepository,
        private GuestRegistrationAccess $access,
        private ParticipantLinks $participantLinks,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws GuestRegistrationNotFound
     * @throws GuestRegistrationRefused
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

        if ($message->releasePaid === false && $this->isPaid($participant)) {
            throw new GuestRegistrationRefused(GuestRegistrationRefusal::Paid);
        }

        $now = $this->clock->now();
        $participant->softDelete($now);
        $participant->updateEmail(null);
        $this->participantLinks->participantRemoved($participant, $now);
        $this->guestRegistrationRepository->delete($registration);
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
    }

    private function isPaid(CompetitionParticipant $participant): bool
    {
        return $participant->registrationStatus === RegistrationStatus::Paid || ($participant->competition->takesRegistrationsByRound() && array_any(
            $this->roundRegistrationRepository->ofParticipant($participant),
            static fn (CompetitionRoundRegistration $registration): bool => $registration->status === RegistrationStatus::Paid,
        ));
    }
}
