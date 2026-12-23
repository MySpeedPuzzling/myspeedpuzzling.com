<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\RegistrationNotManaged;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\UnmarkParticipantPaid;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class UnmarkParticipantPaidHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private RoundRegistrations $roundRegistrations,
    ) {
    }

    /**
     * @throws CompetitionParticipantNotFound
     * @throws RegistrationNotManaged
     * @throws RoundRegistrationRefused
     */
    public function __invoke(UnmarkParticipantPaid $message): void
    {
        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);

        if ($participant->competition->registrationManaged === false) {
            throw new RegistrationNotManaged();
        }

        if ($participant->competition->registrationByRound) {
            // Places, payments and check-ins are per round there (ManageRoundRegistration)
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::ByRound);
        }

        // Only a paid row goes back to reserved - a waitlisted one never jumps the queue this way
        if ($participant->effectiveRegistrationStatus() !== RegistrationStatus::Paid) {
            return;
        }

        $this->roundRegistrations->takeBackPaymentOf($participant);
        $participant->unmarkPaid();
    }
}
