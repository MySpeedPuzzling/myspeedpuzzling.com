<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\ActivityCalendarStreak;

readonly final class ActivityCalendarStreakCalculator
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    /**
     * The streak on a page, by the clock of the player it belongs to. A result that says their tomorrow is of today: before
     * 27 December 2026 the form offered UTC's day in an American evening, and a traveller's phone may be a day ahead of home
     *
     * @param list<string> $activeDays Unique 'Y-m-d' strings of days the player was active. Order-insensitive.
     * @param DateTimeImmutable $now in the player's time zone
     */
    public function calculateAt(array $activeDays, DateTimeImmutable $now): ActivityCalendarStreak
    {
        $tomorrow = $now->modify('+1 day')->format('Y-m-d');

        return $this->calculate($activeDays, new DateTimeImmutable(in_array($tomorrow, $activeDays, true) ? $tomorrow : $now->format('Y-m-d')));
    }

    /**
     * @param list<string> $activeDays Unique 'Y-m-d' strings of days the player was active. Order-insensitive.
     * @param null|DateTimeImmutable $today The day a streak has to reach (or the day before it) to be running - null =
     *                                      the clock's (UTC); the calendar (calculateAt()) and the apps' widget pass the
     *                                      player's own day. A result carries the player's day, and far east that is already
     *                                      UTC's tomorrow: without a given day a streak that reached it is running too
     */
    public function calculate(array $activeDays, null|DateTimeImmutable $today = null): ActivityCalendarStreak
    {
        if ($activeDays === []) {
            return new ActivityCalendarStreak(current: 0, longest: 0, currentStreakDates: [], longestStreakDates: []);
        }

        $uniqueDays = array_values(array_unique($activeDays));
        sort($uniqueDays);

        /** @var non-empty-list<non-empty-list<string>> $runs */
        $runs = [[$uniqueDays[0]]];
        $previousDate = new DateTimeImmutable($uniqueDays[0]);

        for ($i = 1, $n = count($uniqueDays); $i < $n; $i++) {
            $dayStr = $uniqueDays[$i];

            if ($dayStr === $previousDate->modify('+1 day')->format('Y-m-d')) {
                $runs[array_key_last($runs)][] = $dayStr;
            } else {
                $runs[] = [$dayStr];
            }

            $previousDate = new DateTimeImmutable($dayStr);
        }

        $longest = 0;
        foreach ($runs as $run) {
            $longest = max($longest, count($run));
        }

        $longestStreakDates = [];
        foreach ($runs as $run) {
            if (count($run) === $longest) {
                $longestStreakDates = array_merge($longestStreakDates, $run);
            }
        }

        $lastRun = $runs[array_key_last($runs)];
        $lastDay = $lastRun[array_key_last($lastRun)];

        $now = $today ?? $this->clock->now();
        $reachedToday = $lastDay === $now->format('Y-m-d')
            || ($today === null && $lastDay === $now->modify('+1 day')->format('Y-m-d'));

        if ($reachedToday || $lastDay === $now->modify('-1 day')->format('Y-m-d')) {
            return new ActivityCalendarStreak(
                current: count($lastRun),
                longest: $longest,
                currentStreakDates: $lastRun,
                longestStreakDates: $longestStreakDates,
                puzzledToday: $reachedToday,
            );
        }

        return new ActivityCalendarStreak(
            current: 0,
            longest: $longest,
            currentStreakDates: [],
            longestStreakDates: $longestStreakDates,
        );
    }
}
