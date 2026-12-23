<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\MessageHandler\PublishOnlineRoundWhenDoneHandler;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundDay;

/**
 * Whether a round's results are ready for somebody who is not a host of the event: a round timed online only once it is
 * over, its time-up questions had their time and nothing waits for a host - the first half of the rule it publishes itself
 * by (PublishOnlineRoundWhenDoneHandler::nothingWaits()), without its last chance after 30 minutes. One whose clock was never
 * started was not timed: once its day is over. A round without online timing always is. A league's manager publishes by it (docs/features/leagues/managers.md); a host may publish at any time.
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
        return $this->undecided([$round->id->toString()]) === [];
    }

    /**
     * Those of the rounds that only a host may publish yet - the timed ones read at once, the board of an ended one only
     *
     * @param list<string> $roundIds
     *
     * @return list<string>
     */
    public function undecided(array $roundIds): array
    {
        $now = $this->clock->now();
        $undecided = [];

        foreach ($this->onlineRoundRepository->ofRounds($roundIds) as $onlineRound) {
            if ($this->isDecided($onlineRound, $now) === false) {
                $undecided[] = $onlineRound->round->id->toString();
            }
        }

        return $undecided;
    }

    private function isDecided(OnlineRound $onlineRound, DateTimeImmutable $now): bool
    {
        $round = $onlineRound->round;
        // With extra time: decided only once that is over too (extra-time.md)
        $clock = RoundClock::ofOnlineRound($onlineRound, $now);

        // Never started: nobody was timed, the results were typed in - nothing more comes once its day is over
        if ($clock->isWaiting()) {
            $timezone = new DateTimeZone($round->displayTimezone());
            $lastDay = RoundDay::latestStart($round->startsAt, $round->dayKnown)->setTimezone($timezone)->format('Y-m-d');

            return $now->setTimezone($timezone)->format('Y-m-d') > $lastDay;
        }

        $endMs = $clock->finalEndsAtMs();

        return $clock->isOverForEverybody()
            && $endMs !== null
            && PublishOnlineRoundWhenDoneHandler::nothingWaits($this->onlineBoard->fresh($round->id->toString()), RoundClock::milliseconds($now) - $endMs);
    }
}
