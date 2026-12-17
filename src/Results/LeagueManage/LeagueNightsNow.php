<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use SpeedPuzzling\Web\Results\RoundToWorkOn;
use SpeedPuzzling\Web\Value\League\LeagueNightState;

/**
 * What a league's nights ask of their organiser now: the next one, the ones that wait - and the ONE that gets the solid
 * button of the page (docs/features/organizer-pages.md "Buttons"): today's, else the oldest that waits - one published with
 * a time missing after those that nobody sees yet. An event's rounds ask the same (EventRounds).
 *
 * @template T of RoundToWorkOn
 */
readonly final class LeagueNightsNow
{
    /**
     * @param T|null $main
     * @param T|null $next
     * @param list<T> $waitingForTimes played before today, with times missing
     * @param list<T> $waitingToPublish every time is in, not published
     */
    private function __construct(
        public null|RoundToWorkOn $main,
        // Today's that is not published yet, or the first to come
        public null|RoundToWorkOn $next,
        public array $waitingForTimes,
        public array $waitingToPublish,
    ) {
    }

    /**
     * @template N of RoundToWorkOn
     *
     * @param iterable<N> $nights by start
     *
     * @return self<N>
     */
    public static function of(iterable $nights): self
    {
        $today = $todayToPublish = $todayIncomplete = $oldest = $oldestIncomplete = $next = null;
        $waitingForTimes = [];
        $waitingToPublish = [];

        foreach ($nights as $night) {
            if ($next === null && !in_array($night->state, [LeagueNightState::Published, LeagueNightState::Incomplete], true) && ($night->today || $night->toCome)) {
                $next = $night;
            }

            if ($night->state === null || $night->state === LeagueNightState::Published) {
                continue;
            }

            if ($night->state === LeagueNightState::Incomplete) {
                if ($night->today) {
                    $todayIncomplete ??= $night;
                } else {
                    $waitingForTimes[] = $night;
                    $oldestIncomplete ??= $night;
                }

                continue;
            }

            if ($night->today && $night->state !== LeagueNightState::Entered) {
                $today ??= $night;
            } elseif ($night->state === LeagueNightState::Entered) {
                $waitingToPublish[] = $night;
                $todayToPublish ??= $night->today ? $night : null;
            } elseif ($night->state->needsWork()) {
                $waitingForTimes[] = $night;
            }

            if (!$night->today && $night->state->needsWork()) {
                $oldest ??= $night;
            }
        }

        return new self($today ?? $todayToPublish ?? $todayIncomplete ?? $oldest ?? $oldestIncomplete, $next, $waitingForTimes, $waitingToPublish);
    }
}
