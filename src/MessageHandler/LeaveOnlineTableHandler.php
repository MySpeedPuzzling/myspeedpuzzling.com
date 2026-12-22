<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\LeaveOnlineTable;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeTableWrites;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Leaving a table, or taking a knock back (venue-parts.md §4 "As built: F3") - never refused: whoever may not be in the
 * lounge any more may always leave. Every seat of the person in that lounge goes; a table nobody counts at any more starts
 * its 2 minutes. Answers the tables left.
 */
#[AsMessageHandler]
readonly final class LeaveOnlineTableHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private LoungeDays $loungeDays,
        private LoungeTableWrites $writes,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string>
     */
    public function __invoke(LeaveOnlineTable $message): array
    {
        $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);
        $day = $this->loungeDays->ofScope($message->competitionId, $message->scope);

        if ($day === null) {
            return [];
        }

        return $this->writes->leaveOthers($day, $participant, null, $this->clock->now());
    }
}
