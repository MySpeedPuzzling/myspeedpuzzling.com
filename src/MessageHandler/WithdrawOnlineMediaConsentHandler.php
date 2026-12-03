<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\WithdrawOnlineMediaConsent;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class WithdrawOnlineMediaConsentHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionParticipantNotFound
     */
    public function __invoke(WithdrawOnlineMediaConsent $message): void
    {
        // Removed participants too: their photos are kept like anybody's
        $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);
        $participant->withdrawOnlineMediaConsent($this->clock->now());
    }
}
