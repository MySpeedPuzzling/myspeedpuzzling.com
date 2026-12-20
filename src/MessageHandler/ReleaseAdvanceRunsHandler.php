<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunRelease;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ReleaseAdvanceRunsHandler
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private AdvanceRunRelease $advanceRunRelease,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string> the changed entries' refs, for the live updates after the commit
     */
    public function __invoke(ReleaseAdvanceRuns $message): array
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound === null || $onlineRound->round->competition->id->toString() !== strtolower($message->competitionId)) {
            return [];
        }

        if ($message->endsAtMs !== null && RoundClock::fromRound($onlineRound->round, $this->clock->now())->endsAtMs !== $message->endsAtMs) {
            return [];
        }

        return $this->advanceRunRelease->release($onlineRound->round, $message->byHand);
    }
}
