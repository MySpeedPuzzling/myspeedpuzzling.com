<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * One place of the league wizard's "Where and when do you play?": its name, the day of the week it plays (ISO, 1 =
 * Monday), the start time ("HH:MM", TypedClockTime), its time zone (a country with one zone fills it in -
 * LeagueWizardPlacesFormData::zoneOf()) and - when places compete against each other - the side it plays for.
 */
final class LeagueWizardPlaceFormData
{
    public const int NAME_MAX_LENGTH = 60;

    #[Assert\Length(max: self::NAME_MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $name = null;

    #[Assert\Range(min: 1, max: 7, notInRangeMessage: 'organizer_form.number_range')]
    public null|int $weekday = null;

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
}
