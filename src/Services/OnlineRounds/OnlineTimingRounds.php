<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Query\GetFinishersMissingFromRounds;
use SpeedPuzzling\Web\Query\GetOnlineRoundsWaiting;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\EventRound;
use SpeedPuzzling\Web\Results\OnlineRoundGap;
use SpeedPuzzling\Web\Results\OnlineTimingRound;
use SpeedPuzzling\Web\Services\EventRounds;
use SpeedPuzzling\Web\Value\OnlineRoundPhase;
use SpeedPuzzling\Web\Value\OnlineTimingAvailability;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The rounds of an event on its "Online timing" page: where each stands, and which one holds the page's solid button - a
 * round whose clock counts or runs (Control room), else the next one to start (Start timer), else the oldest with
 * something to confirm (Review), and in an event without online timing the next round that could still use it, today's
 * included (Set up). Rounds starting at the same moment share it.
 *
 * The statements do not grow with the rounds: what the Rounds page reads, the rounds themselves and what waits in them -
 * and, once a round of the next one's day has started, who finished it and is not in the next one (one more).
 */
readonly final class OnlineTimingRounds
{
    public function __construct(
        private EventRounds $eventRounds,
        private CompetitionRoundRepository $competitionRoundRepository,
        private GetOnlineRoundsWaiting $getOnlineRoundsWaiting,
        private GetFinishersMissingFromRounds $getFinishersMissingFromRounds,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $onlineRoundIds the rounds that use online timing
     *
     * @return list<OnlineTimingRound> by start
     */
    public function of(Competition $competition, array $onlineRoundIds): array
    {
        $competitionId = $competition->id->toString();
        $availabilities = [];

        foreach ($this->competitionRoundRepository->ofCompetition($competition) as $round) {
            $availabilities[$round->id->toString()] = OnlineTimingAvailability::ofRound($round);
        }

        $waiting = $onlineRoundIds === [] ? [] : $this->getOnlineRoundsWaiting->ofCompetition($competitionId);
        $rounds = $this->eventRounds->of($competitionId);
        $phases = [];

        foreach ($rounds as $round) {
            $phases[$round->round->id] = in_array($round->round->id, $onlineRoundIds, true)
                ? $this->phaseOf($round, $waiting[$round->round->id]['toConfirm'] ?? 0, $waiting[$round->round->id]['extraMinutes'] ?? null)
                : OnlineRoundPhase::NotUsed;
        }

        $mains = self::mains($rounds, $phases, $availabilities, $onlineRoundIds !== []);
        $next = self::startingFirst(array_filter($rounds, static fn (EventRound $round): bool => $phases[$round->round->id]->isBeforeTheStart()));
        $gaps = $this->gapsOf($rounds, $next);

        return array_map(static function (EventRound $round) use ($phases, $availabilities, $waiting, $next, $mains, $gaps): OnlineTimingRound {
            $id = $round->round->id;
            $phase = $phases[$id];
            $isEmpty = $round->entries === 0 && ($phase === OnlineRoundPhase::Due || $phase->isLive());

            return new OnlineTimingRound(
                round: $round,
                phase: $phase,
                availability: $availabilities[$id] ?? OnlineTimingAvailability::InPersonEvent,
                toConfirm: $waiting[$id]['toConfirm'] ?? 0,
                notEntered: $isEmpty || in_array($id, $next, true) ? $waiting[$id]['notEntered'] ?? 0 : 0,
                isEmpty: $isEmpty,
                isMain: in_array($id, $mains, true),
                gap: $gaps[$id] ?? null,
            );
        }, $rounds);
    }

    /**
     * Who finished an earlier round of its day and is not in the next one (B4 "no silent gaps"): asked only for the next
     * rounds, and only when a round of the same day before them has started or has results - else no statement
     *
     * @param list<EventRound> $rounds
     * @param list<string> $next
     *
     * @return array<string, OnlineRoundGap>
     */
    private function gapsOf(array $rounds, array $next): array
    {
        $names = [];
        $earlierOf = [];

        foreach ($rounds as $round) {
            $names[$round->round->id] = $round->round->name;

            if (in_array($round->round->id, $next, true) === false) {
                continue;
            }

            foreach ($rounds as $earlier) {
                if (
                    $earlier->day == $round->day
                    && $earlier->round->startsAt < $round->round->startsAt
                    && ($earlier->results->stopwatchStartedAt !== null || $earlier->withResult > 0)
                ) {
                    $earlierOf[$round->round->id][] = $earlier->round->id;
                }
            }
        }

        $gaps = [];

        foreach ($earlierOf === [] ? [] : $this->getFinishersMissingFromRounds->ofRounds($earlierOf) as $roundId => $missing) {
            $gaps[$roundId] = new OnlineRoundGap(
                count: $missing['count'],
                fromRound: count($missing['from']) === 1 ? ($names[$missing['from'][0]] ?? null) : null,
            );
        }

        return $gaps;
    }

    private function phaseOf(EventRound $round, int $toConfirm, null|int $extraMinutes): OnlineRoundPhase
    {
        $results = $round->results;
        $now = $this->clock->now();
        $clock = RoundClock::fromStopwatch($results->stopwatchStatus, $results->stopwatchStartedAt, $results->stopwatchStoppedAt, $results->minutesLimit ?? 0, $now, $extraMinutes);

        return match (true) {
            $clock->status === RoundClock::SCHEDULED => OnlineRoundPhase::CountingDown,
            // Its extra time after the limit (extra-time.md) still runs: who keeps going may finish - no review yet
            $clock->status === RoundClock::RUNNING, $clock->isInExtraTime() => OnlineRoundPhase::Running,
            // Published: whatever was not confirmed was decided elsewhere - it never asks again
            $results->resultsPublishedAt !== null => OnlineRoundPhase::Finished,
            $clock->hasEnded() => $toConfirm > 0 ? OnlineRoundPhase::ToReview : OnlineRoundPhase::Finished,
            // Never started, though its results are in (typed at the results desk) or it was planned for a past day and nobody is in it
            $round->withResult > 0, $round->state === null => OnlineRoundPhase::Finished,
            $round->today || $round->round->startsAt <= $now => OnlineRoundPhase::Due,
            default => OnlineRoundPhase::ToCome,
        };
    }

    /**
     * @param list<EventRound> $rounds
     * @param array<string, OnlineRoundPhase> $phases
     * @param array<string, OnlineTimingAvailability> $availabilities
     *
     * @return list<string>
     */
    private static function mains(array $rounds, array $phases, array $availabilities, bool $usesOnlineTiming): array
    {
        $live = array_filter($rounds, static fn (EventRound $round): bool => $phases[$round->round->id]->isLive());

        if ($live !== []) {
            // Every round whose clock counts needs somebody to watch it, whenever it was planned
            return array_values(array_map(static fn (EventRound $round): string => $round->round->id, $live));
        }

        if ($usesOnlineTiming === false) {
            // Today's counts while nobody has started it, also when its planned time has passed
            return array_slice(self::startingFirst(array_filter($rounds, static fn (EventRound $round): bool => ($round->toCome || $round->today)
                && $round->results->stopwatchStatus === null
                && $round->results->resultsPublishedAt === null
                && $round->withResult === 0
                && ($availabilities[$round->round->id] ?? null) === OnlineTimingAvailability::Available)), 0, 1);
        }

        $due = self::startingFirst(array_filter($rounds, static fn (EventRound $round): bool => $phases[$round->round->id] === OnlineRoundPhase::Due));
        $toReview = self::startingFirst(array_filter($rounds, static fn (EventRound $round): bool => $phases[$round->round->id] === OnlineRoundPhase::ToReview));

        return $due !== [] ? $due : array_slice($toReview, 0, 1);
    }

    /**
     * The ones of the earliest moment - by start, as EventRounds lists them
     *
     * @param array<int, EventRound> $rounds
     *
     * @return list<string>
     */
    private static function startingFirst(array $rounds): array
    {
        $first = null;
        $ids = [];

        foreach ($rounds as $round) {
            $first ??= $round->round->startsAt;

            if ($round->round->startsAt == $first) {
                $ids[] = $round->round->id;
            }
        }

        return $ids;
    }
}
