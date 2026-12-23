<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\RegistrationNotManaged;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\UndoParticipantCheckIn;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class UndoParticipantCheckInHandler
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
    public function __invoke(UndoParticipantCheckIn $message): void
    {
        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);

        if ($participant->competition->registrationManaged === false) {
            throw new RegistrationNotManaged();
        }

        if ($participant->competition->registrationByRound) {
            // Places, payments and check-ins are per round there (ManageRoundRegistration)
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::ByRound);
        }

        $this->roundRegistrations->undoCheckInsOf($participant);
        $participant->undoCheckIn();
    }
}
