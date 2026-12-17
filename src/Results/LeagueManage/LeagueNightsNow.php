<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use SpeedPuzzling\Web\Value\League\LeagueNightState;

/**
 * What a league's nights ask of their organiser now: the next one, the ones that wait - and the ONE that gets the solid
 * button of the page (docs/features/organizer-pages.md "Buttons"): today's, else the oldest that waits.
 */
readonly final class LeagueNightsNow
{
    /**
     * @param list<LeagueNight> $waitingForTimes played before today, with times missing
     * @param list<LeagueNight> $waitingToPublish every time is in, not published
     */
    private function __construct(
        public null|LeagueNight $main,
        // Today's that is not published yet, or the first to come
        public null|LeagueNight $next,
        public array $waitingForTimes,
        public array $waitingToPublish,
    ) {
    }

    /**
     * @param iterable<LeagueNight> $nights by start
     */
    public static function of(iterable $nights): self
    {
        $today = $todayToPublish = $oldest = $next = null;
        $waitingForTimes = [];
        $waitingToPublish = [];

        foreach ($nights as $night) {
            if ($next === null && $night->state !== LeagueNightState::Published && ($night->today || $night->toCome)) {
                $next = $night;
            }

            if ($night->state === null || $night->state === LeagueNightState::Published) {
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

        return new self($today ?? $todayToPublish ?? $oldest, $next, $waitingForTimes, $waitingToPublish);
    }
}
