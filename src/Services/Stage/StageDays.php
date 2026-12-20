<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The days of an event's stage (docs/features/online-competitions/venue-parts.md §3): the same days as the lounge's and
 * the hall's (LoungeDays - a day is its hall's scope `hall:{competitionId}:{Y-m-d}`), so the stage stays on between two
 * rounds of a day. The stage itself is keyed on the event and the date (OnlineStage) - never on a round.
 */
final readonly class StageDays
{
    public function __construct(
        private LoungeDays $loungeDays,
        private ClockInterface $clock,
    ) {
    }

    public function ofScope(string $competitionId, string $scope): null|LoungeDay
    {
        return $this->loungeDays->ofScope($competitionId, $scope);
    }

    /**
     * @return array<string, LoungeDay> by scope, the earliest first
     */
    public function allOf(string $competitionId): array
    {
        return $this->loungeDays->allOf($competitionId);
    }

    /**
     * The day a host's stage page opens on: the one asked for, else the first that is not over yet (today's, then the
     * next), else the last - null: the event has no online round
     */
    public function pick(string $competitionId, null|string $scope): null|LoungeDay
    {
        $days = $this->allOf($competitionId);

        if ($scope !== null && isset($days[strtolower($scope)])) {
            return $days[strtolower($scope)];
        }

        $now = $this->clock->now();

        foreach ($days as $day) {
            if ($day->closesAt() > $now) {
                return $day;
            }
        }

        return $days === [] ? null : $days[array_key_last($days)];
    }

    public static function dateOf(LoungeDay $day): DateTimeImmutable
    {
        return new DateTimeImmutable(LiveVideoScope::day($day->firstRound()));
    }

    /**
     * "Not before the start" (§3 "Secrets", Jan's rule of 2026-12-19, kept by the coordinator 2026-12-21): a held-back
     * slide goes on air on a day only once **the first online round of that day** has started (its clock running or
     * ended) - the stage is the day's, and so is what it shows. Waiting for the event's last day (as 2026-12-20 had it)
     * made a held slide useless on day 1. So the hosts upload the next day's puzzle slides on that day (the Slides
     * section says so when the event has online rounds on more than one day), and on a day of several rounds a held slide
     * is free once the first of them started - a slide of a later round's puzzle is the hosts' to hold until then.
     */
    public function dayStarted(LoungeDay $day): bool
    {
        $now = $this->clock->now();

        foreach ($day->rounds as $round) {
            $clock = RoundClock::fromRound($round, $now);

            if ($clock->status === RoundClock::RUNNING || $clock->hasEnded()) {
                return true;
            }
        }

        return false;
    }
}
