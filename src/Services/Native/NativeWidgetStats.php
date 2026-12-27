<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Query\GetPlayerActivityCalendar;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\ActivityCalendarStreakCalculator;
use SpeedPuzzling\Web\Services\Statistics\PlayerStatisticsReportBuilder;
use SpeedPuzzling\Web\Value\Statistics\StatisticsPeriod;

/**
 * The `stats` part of `me_v1.json` (docs/features/mobile-apps/widget.md "My puzzling"): the player's running month and
 * year and - members only, a trial included - their days, months and streak. It has no counting rule of its own:
 *
 * - solved / pieces / seconds: the tiles of the player's own Statistics page, scope All
 *   (PlayerStatisticsReportBuilder::totalsWithin());
 * - perMonth: the same page's activity chart (countSolvesPerMonth() - a result known only to its year is in no month,
 *   so the twelve may add up to less than the year's `solved`);
 * - activeDays and the streak: the activity calendar's days (GetPlayerActivityCalendar), the streak over all of them
 *   instead of one month.
 *
 * "Now" is the player's own day. A result's day is stored as typed and never converted. Until December 2026 the form
 * offered the day in UTC (a player without a time zone and without scripts still gets it) - west of Greenwich such an
 * evening's result is on "tomorrow", so a streak may end one day ahead of today.
 */
readonly final class NativeWidgetStats
{
    public function __construct(
        private PlayerStatisticsReportBuilder $reportBuilder,
        private GetPlayerActivityCalendar $getPlayerActivityCalendar,
        private ActivityCalendarStreakCalculator $streakCalculator,
    ) {
    }

    /**
     * @param DateTimeImmutable $now in the player's time zone
     * @param array<string, int> $solvesPerMonth GetPlayerSolvedPuzzles::countSolvesPerMonth() of the player
     * @return array<string, mixed>
     */
    public function of(PlayerProfile $profile, DateTimeImmutable $now, array $solvesPerMonth): array
    {
        $today = $now->format('Y-m-d');
        $month = $now->format('Y-m');
        $year = $now->format('Y');
        $isMember = $profile->activeMembership;

        [$yearTotals, $monthTotals] = $this->reportBuilder->totalsWithin(
            $profile->playerId,
            StatisticsPeriod::year((int) $year),
            StatisticsPeriod::month((int) $year, (int) $now->format('n')),
        );

        $activeDays = $isMember ? $this->getPlayerActivityCalendar->activeDaysUntil($profile->playerId, StatisticsPeriod::year((int) $year)->to) : [];

        return [
            'today' => $today,
            'month' => [
                'key' => $month,
                'solved' => $monthTotals->solves,
                'pieces' => $monthTotals->pieces,
                'seconds' => $monthTotals->seconds,
                'activeDays' => $isMember ? array_values(array_map(
                    static fn (string $day): int => (int) substr($day, 8),
                    array_filter($activeDays, static fn (string $day): bool => str_starts_with($day, $month . '-')),
                )) : null,
            ],
            'year' => [
                'key' => $year,
                'solved' => $yearTotals->solves,
                'pieces' => $yearTotals->pieces,
                'seconds' => $yearTotals->seconds,
                'perMonth' => $isMember ? array_map(
                    static fn (int $number): int => $solvesPerMonth[sprintf('%s-%02d', $year, $number)] ?? 0,
                    range(1, 12),
                ) : null,
            ],
            'streak' => $isMember && $profile->streakOptedOut === false ? $this->streak($activeDays, $now) : null,
        ];
    }

    /**
     * @param list<string> $activeDays
     * @return array{current: int, longest: int, lastDay: null|string}
     */
    private function streak(array $activeDays, DateTimeImmutable $now): array
    {
        // The day it already is somewhere the form takes its day from (UTC) or for the player - a day after that is a
        // typo and no part of a streak
        $today = $now->format('Y-m-d');
        $latest = max($today, $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'));
        $days = array_values(array_filter($activeDays, static fn (string $day): bool => $day <= $latest));
        $lastDay = $days === [] ? null : $days[array_key_last($days)];

        $streak = $this->streakCalculator->calculate($days, new DateTimeImmutable(max($today, $lastDay ?? $today)));

        return [
            'current' => $streak->current,
            'longest' => $streak->longest,
            'lastDay' => $lastDay,
        ];
    }
}
