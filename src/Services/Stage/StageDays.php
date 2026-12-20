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
     * "Not before the start" (§3 "Secrets"): a held-back slide may go on air only once **every** online round of the
     * **event** has started (its clock running or ended) - a slide holding round 2's puzzle must not show while round
     * 2's puzzlers wait in the lobby. The deck belongs to the event, not the day (OnlineSlide), so on a multi-day event a
     * slide held for day 2 waits for day 2 too: never early, at the price that a held slide of day 1 also waits for the
     * last day. The strictest reading; a slide tied to one round or day is a question for Jan.
     */
    public function everyRoundStarted(LoungeDay $day): bool
    {
        $now = $this->clock->now();

        foreach ($day->eventRounds === [] ? $day->rounds : $day->eventRounds as $round) {
            $clock = RoundClock::fromRound($round, $now);

            if ($clock->status !== RoundClock::RUNNING && $clock->hasEnded() === false) {
                return false;
            }
        }

        return true;
    }
}
