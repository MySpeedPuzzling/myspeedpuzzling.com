<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\RefuseAnswerReminders;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Of a removed row too: they may register again.
 */
#[AsMessageHandler]
readonly final class RefuseAnswerRemindersHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RefuseAnswerReminders $message): void
    {
        $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId)->refuseAnswerReminders($this->clock->now());
    }
}
