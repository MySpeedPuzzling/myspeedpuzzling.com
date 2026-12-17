<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\FormData\EventWizardDateRoundFormData;
use SpeedPuzzling\Web\FormData\EventWizardDatesFormData;
use SpeedPuzzling\Web\Results\EventWizardSeriesEdition;
use SpeedPuzzling\Web\Results\EventWizardSeriesRound;
use SpeedPuzzling\Web\Value\EventWizard\DateRoundRow;
use SpeedPuzzling\Web\Value\EditionDateRuleKind;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * "Add the next dates" (W3) asks only what the series' last dates do not say (Jan's smart forms): the rule when the last
 * dates follow one (every week on a weekday, the Nth or the last weekday of every month), starting the day after the
 * last one, and the rounds of the latest date that has any - who competes, the time limit, the start time of each, never
 * its puzzles or people. A last date still without rounds does not make the next ones empty too; "No rounds" is
 * preselected only when none of the last dates has one. Nothing inferable = the form's defaults.
 */
final class EventWizardDatesPrefill
{
    private const int DATES_READ = 4;

    /**
     * @param list<EventWizardSeriesEdition> $editions the series' editions by day (GetEventWizardSeries::editions())
     * @return null|DateTimeImmutable the day whose rounds were filled in
     */
    public static function apply(EventWizardDatesFormData $data, array $editions): null|DateTimeImmutable
    {
        $dated = [];

        foreach ($editions as $edition) {
            $day = self::dayOf($edition);

            if ($day !== null) {
                $dated[] = ['day' => $day, 'rounds' => $edition->rounds];
            }
        }

        $dated = array_slice($dated, -self::DATES_READ);
        $last = array_last($dated)['day'] ?? null;

        if ($last === null) {
            return null;
        }

        $data->starting = $last->modify('+1 day');
        $data->weekday = (int) $last->format('N');
        self::applyRule($data, array_column($dated, 'day'));

        $like = array_find(array_reverse($dated), static fn (array $date): bool => $date['rounds'] !== []);

        if ($like === null) {
            $data->withRounds = false;

            return null;
        }

        // Its rounds, the first as the first round, the rest as more rounds (at most the template's number)
        $data->withRounds = true;
        $rounds = array_slice($like['rounds'], 0, DateRoundRow::MAX_PER_DATE);
        $first = array_shift($rounds);
        $data->category = $first->category;
        $data->teamSize = $first->teamSize;
        $data->minutesLimit = $first->minutesLimit ?? $data->minutesLimit;
        $data->startTime = self::startTime($first);
        $data->moreRounds = array_map(static fn (EventWizardSeriesRound $round): EventWizardDateRoundFormData => new EventWizardDateRoundFormData(
            category: $round->category,
            startTime: self::startTime($round),
            minutesLimit: $round->minutesLimit ?? EventWizardDefaults::MINUTES_LIMIT,
            teamSize: $round->teamSize,
        ), $rounds);

        return $like['day'];
    }

    /**
     * The edition's own day, else its first round's (an edition may be dated by its rounds alone)
     */
    private static function dayOf(EventWizardSeriesEdition $edition): null|DateTimeImmutable
    {
        $first = $edition->rounds[0] ?? null;

        if ($edition->dateFrom !== null || $first === null) {
            return $edition->dateFrom;
        }

        return new DateTimeImmutable(RoundTimezone::toLocal($first->startsAt, RoundTimezone::resolve($first->timezone))->format('Y-m-d'), new DateTimeZone('UTC'));
    }

    private static function startTime(EventWizardSeriesRound $round): null|string
    {
        return $round->startTimeKnown ? RoundTimezone::toLocal($round->startsAt, RoundTimezone::resolve($round->timezone))->format('H:i') : null;
    }

    /**
     * @param list<DateTimeImmutable> $days at least one, in order
     */
    private static function applyRule(EventWizardDatesFormData $data, array $days): void
    {
        if (count($days) < 2) {
            return;
        }

        $weekly = true;
        $sameWeekday = true;
        $monthly = true;

        for ($i = 1; $i < count($days); $i++) {
            $weekly = $weekly && $days[$i - 1]->diff($days[$i])->days === 7;
            $sameWeekday = $sameWeekday && $days[$i - 1]->format('N') === $days[$i]->format('N');
            $months = ((int) $days[$i]->format('Y') * 12 + (int) $days[$i]->format('n')) - ((int) $days[$i - 1]->format('Y') * 12 + (int) $days[$i - 1]->format('n'));
            $monthly = $monthly && $months === 1;
        }

        if ($weekly) {
            $data->how = EventWizardDatesFormData::HOW_REPEAT;
            $data->rule = EditionDateRuleKind::Weekly;

            return;
        }

        if ($sameWeekday === false || $monthly === false) {
            return;
        }

        $nths = array_unique(array_map(static fn (DateTimeImmutable $day): int => intdiv((int) $day->format('j') - 1, 7) + 1, $days));
        $allLast = array_filter($days, static fn (DateTimeImmutable $day): bool => (int) $day->format('j') + 7 > (int) $day->format('t')) === $days;

        if (count($nths) === 1 && $nths[array_key_first($nths)] <= 4) {
            $data->how = EventWizardDatesFormData::HOW_REPEAT;
            $data->rule = EditionDateRuleKind::NthWeekday;
            $data->nth = $nths[array_key_first($nths)];
        } elseif ($allLast) {
            $data->how = EventWizardDatesFormData::HOW_REPEAT;
            $data->rule = EditionDateRuleKind::LastWeekday;
        }
    }
}
