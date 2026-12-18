<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use DateTimeImmutable;

/**
 * Which nights "How many of the N nights count?" means - for each week that counts its first regular night (a week
 * without one: the week's first day), in order. An awards night and the weeks without puzzling are no such week, as N
 * counts them; a whole week without one between two of them is named as a week without puzzling. Shown under the
 * question in the league wizard and on the league's settings page in one sentence
 * (`league_wizard/_counting_nights.html.twig`, creation-wizard.md "A league").
 */
final readonly class LeagueCountingWeekDays
{
    /**
     * @param list<DateTimeImmutable> $days local days, one per week that counts
     * @param bool $oneWeekday every regular night is on the same day of the week - the days are the nights themselves;
     *        else the places play on different days and a day stands for its week
     * @param list<DateTimeImmutable> $skipped the weeks without puzzling between them, each by the day a week after
     *        the one before it - the gap in the list ("18 Jan, 1 Feb" leaves out the week of 25 Jan)
     */
    public function __construct(
        public array $days,
        public bool $oneWeekday,
        public array $skipped = [],
    ) {
    }

    /**
     * @param iterable<array{id: string, startsOn: null|DateTimeImmutable, counts: bool, ...}> $weeks
     * @param iterable<array{weekId: string, day: DateTimeImmutable}> $nights the regular nights (no make-ups), local days
     *
     * @return self without days when a week that counts has neither a night nor a day (then they would not be N)
     */
    public static function of(iterable $weeks, iterable $nights): self
    {
        $firstNights = [];
        $weekdays = [];

        foreach ($nights as $night) {
            // A plain calendar day: places in other zones compare by their own local day
            $day = new DateTimeImmutable($night['day']->format('Y-m-d'));
            $weekdays[$day->format('N')] = true;

            if (isset($firstNights[$night['weekId']]) === false || $day < $firstNights[$night['weekId']]) {
                $firstNights[$night['weekId']] = $day;
            }
        }

        $days = [];

        foreach ($weeks as $week) {
            if ($week['counts'] === false) {
                continue;
            }

            $day = $firstNights[$week['id']] ?? $week['startsOn'];

            if ($day === null) {
                return new self([], true);
            }

            $days[] = $day;
        }

        usort($days, static fn (DateTimeImmutable $a, DateTimeImmutable $b): int => $a <=> $b);
        $skipped = [];

        foreach ($days as $i => $day) {
            // Only whole weeks, as the wizard's season (LeagueWizardState::skippedWeeks()): a night moved by a few days
            // leaves no week out
            for ($next = $i > 0 ? $days[$i - 1]->modify('+7 days') : $day; $next->modify('+6 days') < $day; $next = $next->modify('+7 days')) {
                $skipped[] = $next;
            }
        }

        return new self($days, count($weekdays) <= 1, $skipped);
    }
}
