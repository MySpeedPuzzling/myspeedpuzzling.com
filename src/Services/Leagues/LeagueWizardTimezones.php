<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeZone;

/**
 * The time zones a league wizard place may be in (creation-wizard.md "A league"): the IANA list, a country's own zones
 * first. A country with one zone fills it in; a country with several (US, Canada, Australia, Brazil, Mexico, Russia…)
 * makes the organiser choose - a night typed as 19:00 is stored in the place's own zone, never guessed. Pure.
 */
final readonly class LeagueWizardTimezones
{
    /**
     * @return list<string> the IANA zones of the country (its lower-case code, as CountryCode names it), none for an
     *                      unknown code
     */
    public static function ofCountry(null|string $countryCode): array
    {
        if ($countryCode === null || preg_match('/^[a-z]{2}$/', $countryCode) !== 1) {
            return [];
        }

        try {
            return DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, strtoupper($countryCode));
        } catch (\ValueError) {
            return [];
        }
    }

    /**
     * The country's zone when it has exactly one, else null (the organiser picks)
     */
    public static function onlyZoneOf(null|string $countryCode): null|string
    {
        $zones = self::ofCountry($countryCode);

        return count($zones) === 1 ? $zones[0] : null;
    }

    public static function isZone(string $zone): bool
    {
        return in_array($zone, DateTimeZone::listIdentifiers(), true);
    }

    /**
     * @return array<string, string> label => IANA zone, every zone
     */
    public static function choices(): array
    {
        $choices = [];

        foreach (DateTimeZone::listIdentifiers() as $zone) {
            $choices[str_replace('_', ' ', $zone)] = $zone;
        }

        return $choices;
    }
}
