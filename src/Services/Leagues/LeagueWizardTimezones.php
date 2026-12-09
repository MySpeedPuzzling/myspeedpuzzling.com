<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Value\RoundTimezone;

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

    /**
     * Whether the country's zones keep more than one clock (US, Canada, Australia, Mexico, Brazil, Russia, Spain with the
     * Canaries, Portugal with the Azores…) - the event wizard then asks the zone. Zones keeping the same clock all year
     * (Germany's Berlin and Busingen, Malaysia's two) are one answer, not a question.
     * Compared in winter and in summer, so zones differing only in summer count as two.
     */
    public static function hasSeveralClocks(null|string $countryCode): bool
    {
        $zones = self::ofCountry($countryCode);

        if (count($zones) < 2) {
            return false;
        }

        // Mid-winter and mid-summer: zones differing only with daylight saving count as two clocks. Fixed days, not
        // the clock - the answer is a property of the zones, the same on every request
        $winter = new DateTimeImmutable('2026-01-15 12:00:00', new DateTimeZone('UTC'));
        $summer = new DateTimeImmutable('2026-07-15 12:00:00', new DateTimeZone('UTC'));
        $clocks = [];

        foreach ($zones as $zone) {
            $timezone = new DateTimeZone($zone);
            $clocks[$timezone->getOffset($winter) . '|' . $timezone->getOffset($summer)] = true;
        }

        return count($clocks) > 1;
    }

    /**
     * The zone an event of the country starts in unless the organiser picks another: its default (RoundTimezone), or
     * its first zone when that default is not one of its own (Antarctica, Greenland…). Null for no country.
     */
    public static function defaultOf(null|string $countryCode): null|string
    {
        $zones = self::ofCountry($countryCode);

        if ($zones === []) {
            return null;
        }

        $default = RoundTimezone::resolve(null, $countryCode);

        return in_array($default, $zones, true) ? $default : $zones[0];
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
