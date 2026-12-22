<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\MessageHandler\PublishOnlineRoundWhenDoneHandler;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Whether a round's results are ready for somebody who is not a host of the event: a round timed online only once it is
 * over, its time-up questions had their time and nothing waits for a host - the first half of the rule it publishes itself
 * by (PublishOnlineRoundWhenDoneHandler::nothingWaits()), without its last chance after 30 minutes. A round without online
 * timing always is. A league's manager publishes by it (docs/features/leagues/managers.md); a host may publish at any time.
 */
final readonly class OnlineRoundDecided
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineBoard $onlineBoard,
        private ClockInterface $clock,
    ) {
    }

    public function check(CompetitionRound $round): bool
    {
        $roundId = $round->id->toString();

        if ($this->onlineRoundRepository->ofRound($roundId) === null) {
            return true;
        }

        $now = $this->clock->now();
        $clock = RoundClock::fromRound($round, $now);

        return $clock->hasEnded()
            && $clock->endsAtMs !== null
            && PublishOnlineRoundWhenDoneHandler::nothingWaits($this->onlineBoard->fresh($roundId), RoundClock::milliseconds($now) - $clock->endsAtMs);
    }
}
