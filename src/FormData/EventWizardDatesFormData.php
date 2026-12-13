<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Services\EventWizard\EventWizardDefaults;
use SpeedPuzzling\Web\Value\EventWizard\DateRoundRow;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * The event creation wizard's "Dates + each date's round" (W-creation-wizard-research.md §3.7, W3): the rule of "Add
 * several dates" (AddEditionsFormData - the same validation, preview and names) plus what each new date's round is.
 * Read from the query string (EventWizardDatesFormType, a GET form like the classic page).
 *
 * "Rounds on each date" is a template: the first round (the scalar fields below - the query keys of every older link)
 * plus `moreRounds`; the list of dates then shows each date with these rounds to change one by one (DateRoundRow).
 */
final class EventWizardDatesFormData extends AddEditionsFormData
{
    // false = "No rounds - just dates on the calendar" (null - left out of a hand-made URL - = with rounds)
    public null|bool $withRounds = true;

    // null (left out) = solo
    public null|RoundCategory $category = RoundCategory::Solo;

    public null|int $teamSize = null;

    public null|int $minutesLimit = EventWizardDefaults::MINUTES_LIMIT;

    // "HH:MM", local in the series' zone - the start of every date's round
    public null|string $startTime = null;

    // The zone of the start - asked only for a series in a country with several clocks (US, Canada, Australia…); null =
    // the series' zone (EventWizardSeriesDatesController)
    public null|string $timezone = null;

    // The rounds after the first one every date gets ("+ Add another round")
    /** @var list<EventWizardDateRoundFormData> */
    public array $moreRounds = [];

    public function hasRounds(): bool
    {
        return $this->withRounds !== false;
    }

    public function roundCategory(): RoundCategory
    {
        return $this->category ?? RoundCategory::Solo;
    }

    /**
     * What every date's list starts with - the first round and the more rounds, earliest first; empty with "No rounds"
     *
     * @return list<DateRoundRow>
     */
    public function templateRows(): array
    {
        if ($this->hasRounds() === false) {
            return [];
        }

        $rows = [DateRoundRow::of($this->roundCategory(), $this->startTime, $this->minutesLimit, $this->teamSize)];

        foreach (array_slice($this->moreRounds, 0, DateRoundRow::MAX_PER_DATE - 1) as $round) {
            $rows[] = DateRoundRow::of($round->category ?? RoundCategory::Solo, $round->startTime, $round->minutesLimit, $round->teamSize);
        }

        return DateRoundRow::sorted($rows);
    }

    /**
     * The earliest start of the template ("HH:MM") - what "When it happens" says (SeriesScheduleText)
     */
    public function firstStartTime(): null|string
    {
        foreach ($this->templateRows() as $row) {
            return $row->normalizedStartTime();
        }

        return null;
    }
}
