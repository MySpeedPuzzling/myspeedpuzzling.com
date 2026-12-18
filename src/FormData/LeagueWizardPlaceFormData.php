<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * One place of the league wizard's "Where and when do you play?": its name, the day of the week it plays (ISO, 1 =
 * Monday) or "The day changes" (DAY_CHANGES - never a weekday: each week's day is picked in the season strip, `days`,
 * or stays not known yet, RoundDay), the start time ("HH:MM", TypedClockTime), its time zone (a country with one zone
 * fills it in - LeagueWizardPlacesFormData::zoneOf()) and - when places compete against each other - the side it plays
 * for.
 */
final class LeagueWizardPlaceFormData
{
    public const int NAME_MAX_LENGTH = 60;
    /** The weekday choice "The day changes" - appended after Sunday, never read as a day of the week */
    public const int DAY_CHANGES = 8;

    #[Assert\Length(max: self::NAME_MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $name = null;

    #[Assert\Range(min: 1, max: self::DAY_CHANGES, notInRangeMessage: 'organizer_form.number_range')]
    public null|int $weekday = null;

    /**
     * The day it plays in each week while "The day changes": the week's first day (Y-m-d) => the day picked (Y-m-d), ''
     * = not known yet. Read through LeagueWizardPlacesFormData::pickedDays() - only played weeks, only days of the week.
     *
     * @var array<string, null|string>
     */
    public array $days = [];

    public null|string $startTime = null;

    public null|string $timezone = null;

    #[Assert\Length(max: 60, maxMessage: 'organizer_form.too_long')]
    public null|string $side = null;

    /**
     * Something of it is filled in - the time zone is by itself
     */
    public function isStarted(): bool
    {
        return $this->isFilled() || $this->weekday !== null || trim((string) $this->startTime) !== '';
    }

    public function isFilled(): bool
    {
        return trim((string) $this->name) !== '';
    }

    public function dayChanges(): bool
    {
        return $this->weekday === self::DAY_CHANGES;
    }

    /**
     * Its ISO weekday (1 = Monday) - null while none is picked and while the day changes
     */
    public function fixedWeekday(): null|int
    {
        return $this->weekday !== null && $this->weekday >= 1 && $this->weekday <= 7 ? $this->weekday : null;
    }
}
