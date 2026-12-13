<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\EventWizard;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\FormType\EventWizardBasicsFormType;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * One round of one date on the series' "Dates and rounds" list (creation-wizard.md "Each date's rounds"): who competes,
 * the start (local "HH:MM" in the series' zone), the time limit and - for teams - the expected team size. Kept as typed
 * (strings), so a refused list comes back exactly as it was sent; `invalidFields()` names what is wrong.
 */
readonly final class DateRoundRow
{
    // At most this many rounds on one date (the template and every date alike)
    public const int MAX_PER_DATE = 6;

    public const string FIELD_CATEGORY = 'category';
    public const string FIELD_START_TIME = 'startTime';
    public const string FIELD_MINUTES_LIMIT = 'minutesLimit';
    public const string FIELD_TEAM_SIZE = 'teamSize';

    public function __construct(
        public string $category,
        public string $startTime,
        public string $minutesLimit,
        public string $teamSize = '',
    ) {
    }

    public static function of(RoundCategory $category, null|string $startTime, null|int $minutesLimit, null|int $teamSize): self
    {
        return new self(
            category: $category->value,
            startTime: EventWizardBasicsFormType::startTime($startTime ?? '') ?? ($startTime ?? ''),
            minutesLimit: $minutesLimit !== null ? (string) $minutesLimit : '',
            teamSize: $teamSize !== null ? (string) $teamSize : '',
        );
    }

    /**
     * A row as the page posted it - anything that is not a list of strings reads as empty fields
     */
    public static function fromPosted(mixed $posted): self
    {
        $posted = is_array($posted) ? $posted : [];
        $field = static fn (string $name): string => isset($posted[$name]) && is_string($posted[$name]) ? trim($posted[$name]) : '';

        return new self(
            category: $field(self::FIELD_CATEGORY),
            startTime: $field(self::FIELD_START_TIME),
            minutesLimit: $field(self::FIELD_MINUTES_LIMIT),
            teamSize: $field(self::FIELD_TEAM_SIZE),
        );
    }

    public function roundCategory(): null|RoundCategory
    {
        return RoundCategory::tryFrom($this->category);
    }

    /**
     * "HH:MM", null when the typed start is no time of day (a native time field may send seconds: "19:00:00")
     */
    public function normalizedStartTime(): null|string
    {
        $time = preg_match('/^(\d{1,2}:\d{2}):00$/', $this->startTime, $matches) === 1 ? $matches[1] : $this->startTime;

        return EventWizardBasicsFormType::startTime($time);
    }

    public function minutes(): null|int
    {
        if (preg_match('/^\d{1,4}$/', $this->minutesLimit) !== 1 || (int) $this->minutesLimit < 1) {
            return null;
        }

        return (int) $this->minutesLimit;
    }

    /**
     * The expected team size of a team round - null for solo and pairs, and for a team round left without one
     */
    public function size(): null|int
    {
        if ($this->roundCategory() !== RoundCategory::Team || preg_match('/^\d{1,2}$/', $this->teamSize) !== 1) {
            return null;
        }

        return (int) $this->teamSize;
    }

    /**
     * @return list<string> the FIELD_* constants of what is wrong - empty = the round can be created
     */
    public function invalidFields(): array
    {
        $invalid = [];

        if ($this->roundCategory() === null) {
            $invalid[] = self::FIELD_CATEGORY;
        }

        if ($this->normalizedStartTime() === null) {
            $invalid[] = self::FIELD_START_TIME;
        }

        if ($this->minutes() === null) {
            $invalid[] = self::FIELD_MINUTES_LIMIT;
        }

        if ($this->roundCategory() === RoundCategory::Team && $this->teamSize !== '') {
            $size = preg_match('/^\d{1,2}$/', $this->teamSize) === 1 ? (int) $this->teamSize : 0;

            if ($size < CompetitionRound::TEAM_SIZE_MIN || $size > CompetitionRound::TEAM_SIZE_MAX) {
                $invalid[] = self::FIELD_TEAM_SIZE;
            }
        }

        return $invalid;
    }

    /**
     * Rows by their start, earliest first (a row without a valid start keeps its place after the valid ones)
     *
     * @param list<self> $rows
     * @return list<self>
     */
    public static function sorted(array $rows): array
    {
        usort($rows, static fn (self $a, self $b): int => ($a->normalizedStartTime() ?? '99:99') <=> ($b->normalizedStartTime() ?? '99:99'));

        return $rows;
    }
}
