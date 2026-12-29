<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;

/**
 * The e-mail address of a registration made without an account goes at once when the person ends the registration
 * (docs/features/competitions-management/registration.md "Without an account") - by its link, or by the account they connected
 * it to. So does what they answered when they registered, a phone number too, with an account or without one. Removed by the
 * organiser it stays until the event's addresses go (EraseParticipantEmails): the link then says what happened. Call after
 * the row is removed.
 */
readonly final class GuestRegistrationAddress
{
    public function __construct(
        private GuestRegistrationRepository $guestRegistrationRepository,
    ) {
    }

    public function forget(CompetitionParticipant $participant): void
    {
        $participant->forgetRegistrationAnswers();
        $registration = $this->guestRegistrationRepository->findOfParticipant($participant->id->toString());

        if ($registration !== null) {
            $participant->updateEmail(null);
            $this->guestRegistrationRepository->delete($registration);
        }
    }
}
