<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersClosed;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Message\ChangeRegistrationAnswers;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Services\RegistrationOwnQuestions;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChangeRegistrationAnswersHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private RegistrationOwnQuestions $ownQuestions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws CompetitionParticipantNotFound
     * @throws RegistrationAnswersClosed
     * @throws RegistrationAnswersMissing
     */
    public function __invoke(ChangeRegistrationAnswers $message): void
    {
        if ($this->isCompetitionPubliclyVisible->check($message->competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $rows = $this->getCompetitionParticipants->getPlayerConnections($message->competitionId, $message->playerId);

        if ($rows === []) {
            throw new CompetitionParticipantNotFound();
        }

        foreach ($rows as $participantId) {
            $this->ownQuestions->change($this->participantRepository->get($participantId), $message->answers, $message->shownAnswers, $this->clock->now(), $message->playerId);
        }
    }
}
