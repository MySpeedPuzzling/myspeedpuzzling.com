<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * When a round may be solved offline (docs/features/online-competitions/venue-parts.md §7) - the one rule about the time:
 * while the round waits for its start, and again once it is over for everybody (the extra time too), to the end of the last
 * of the days its hosts gave (OnlineRound::$advanceAfterDays), counted in the event's time zone. Never while it counts down
 * or runs. Whether somebody may at all: AdvanceSolving.
 */
#[Exclude]
final readonly class AdvanceWindow
{
    private function __construct(
        // The round waits: what is solved now is kept secret until its end
        public bool $isBefore,
        // The round is over and the days after it run
        public bool $isAfter,
        // The days after it have passed
        public bool $isOver,
        // The last day after the round (a day of the event, at midnight UTC as OnlineRound::$advanceFrom) - by the plan as long as
        // the round is not over. Null: not after the round, or nobody knows yet when it is
        public null|DateTimeImmutable $lastDay,
        // When the round ended for everybody - null: it has not
        private null|int $roundEndMs,
    ) {
    }

    public static function of(OnlineRound $onlineRound, DateTimeImmutable $now): self
    {
        $clock = RoundClock::ofOnlineRound($onlineRound, $now);
        $endMs = $clock->isOverForEverybody() ? $clock->finalEndsAtMs() : null;
        $zone = new DateTimeZone($onlineRound->round->displayTimezone());
        $lastDay = null;

        if ($onlineRound->advanceAfterDays > 0 && ($endMs !== null || $onlineRound->round->isStartKnown())) {
            $end = $endMs === null ? AdvanceRunRelease::plannedEnd($onlineRound->round) : new DateTimeImmutable('@' . intdiv($endMs, 1000));
            $lastDay = new DateTimeImmutable($end->setTimezone($zone)->format('Y-m-d'), new DateTimeZone('UTC'))->modify(sprintf('+%d days', $onlineRound->advanceAfterDays));
        }

        $isAfter = $endMs !== null && $lastDay !== null && $now->setTimezone($zone)->format('Y-m-d') <= $lastDay->format('Y-m-d');

        return new self(
            isBefore: $clock->isWaiting(),
            isAfter: $isAfter,
            isOver: $endMs !== null && $lastDay !== null && $isAfter === false,
            lastDay: $lastDay,
            roundEndMs: $endMs,
        );
    }

    public function isOpen(): bool
    {
        return $this->isBefore || $this->isAfter;
    }

    /**
     * A solve begun at this moment (epoch ms) was begun after the round - false for one that has not begun
     */
    public function isAfterTheRound(null|int $startedAtMs): bool
    {
        return $this->roundEndMs !== null && $startedAtMs !== null && $startedAtMs >= $this->roundEndMs;
    }
}
