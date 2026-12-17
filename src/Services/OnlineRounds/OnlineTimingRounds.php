<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Query\GetOnlineRoundsWaiting;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\EventRound;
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
 * The statements do not grow with the rounds: what the Rounds page reads, the rounds themselves and what waits in them.
 */
readonly final class OnlineTimingRounds
{
    public function __construct(
        private EventRounds $eventRounds,
        private CompetitionRoundRepository $competitionRoundRepository,
        private GetOnlineRoundsWaiting $getOnlineRoundsWaiting,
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
                ? $this->phaseOf($round, $waiting[$round->round->id]['toConfirm'] ?? 0)
                : OnlineRoundPhase::NotUsed;
        }

        $mains = self::mains($rounds, $phases, $availabilities, $onlineRoundIds !== []);
        $next = self::startingFirst(array_filter($rounds, static fn (EventRound $round): bool => $phases[$round->round->id]->isBeforeTheStart()));

        return array_map(static function (EventRound $round) use ($phases, $availabilities, $waiting, $next, $mains): OnlineTimingRound {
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
            );
        }, $rounds);
    }

    private function phaseOf(EventRound $round, int $toConfirm): OnlineRoundPhase
    {
        $results = $round->results;
        $now = $this->clock->now();
        $clock = RoundClock::fromStopwatch($results->stopwatchStatus, $results->stopwatchStartedAt, $results->stopwatchStoppedAt, $results->minutesLimit ?? 0, $now);

        return match (true) {
            $clock->status === RoundClock::SCHEDULED => OnlineRoundPhase::CountingDown,
            $clock->status === RoundClock::RUNNING => OnlineRoundPhase::Running,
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
