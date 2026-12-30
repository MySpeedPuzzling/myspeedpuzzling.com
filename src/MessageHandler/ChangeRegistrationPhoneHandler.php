<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Message\ChangeRegistrationPhone;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChangeRegistrationPhoneHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws CompetitionParticipantNotFound
     * @throws RegistrationAnswersMissing
     */
    public function __invoke(ChangeRegistrationPhone $message): void
    {
        if ($this->isCompetitionPubliclyVisible->check($message->competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $rows = $this->getCompetitionParticipants->getPlayerConnections($message->competitionId, $message->playerId);

        if ($rows === []) {
            throw new CompetitionParticipantNotFound();
        }

        foreach ($rows as $participantId) {
            $participant = $this->participantRepository->get($participantId);
            $participant->updatePhone($participant->competition->registrationQuestions()->changedPhone($message->phone, $message->shownPhone, $participant->phone));
        }
    }
}
