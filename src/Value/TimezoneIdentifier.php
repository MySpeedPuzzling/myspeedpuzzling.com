<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeZone;
use IntlTimeZone;

/**
 * The one rule for what `player.timezone` may hold (docs/features/player-timezone.md): an IANA identifier PHP lists in
 * `\DateTimeZone::listIdentifiers()` **and ICU knows too** - nothing else is ever stored, offered or printed.
 *
 * PHP and ICU carry a tz database each, and PHP's is often newer: an `IntlDateFormatter` throws for a zone only PHP has
 * heard of. Every list of zones and every check of one therefore goes through this class, never through
 * `listIdentifiers()` (TimezoneIdentifierTest). A place whose zone is too new for ICU gets one with the same clock today.
 *
 * Browsers do not always report the current tzdata name: Chrome answers `Asia/Calcutta` or `Europe/Kiev` (the CLDR
 * names ICU keeps), while PHP lists `Asia/Kolkata` and `Europe/Kyiv`. Such an alias is turned into the listed zone it
 * links to (same rules, same clock); anything that is not a zone at all is refused.
 */
final class TimezoneIdentifier
{
    /**
     * Zones younger than the ICU we run, each with an older one that keeps the same clock since the day the new one
     * began (Coyhaique: 2025, on Punta Arenas time; Ciudad Juárez: 30 November 2022, on Mountain Time with the daylight
     * saving of the USA - no older Mexican zone has that). Used only while ICU does not know the name: see newerThanIcu()
     */
    private const array SAME_CLOCK = [
        'America/Coyhaique' => 'America/Punta_Arenas',
        'America/Ciudad_Juarez' => 'America/Denver',
    ];

    /**
     * @var null|array<string, true>
     */
    private static null|array $listed = null;

    /**
     * @var null|array<string, string>
     */
    private static null|array $aliases = null;

    /**
     * @var null|array<string, string>
     */
    private static null|array $countryCodes = null;

    /**
     * @return null|string the listed identifier, or null for an empty or unknown value
     */
    public static function normalize(mixed $value): null|string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || strlen($value) > 64) {
            return null;
        }

        if (self::isListed($value)) {
            return $value;
        }

        return self::aliases()[$value] ?? null;
    }

    /**
     * A stored zone as it is computed and printed with: itself, or the zone of the same clock while ICU does not know it.
     * Old names are not followed here - normalize() does that for what comes from outside.
     */
    public static function known(null|string $stored): null|string
    {
        if ($stored === null) {
            return null;
        }

        return self::isListed($stored) ? $stored : (self::newerThanIcu()[$stored] ?? null);
    }

    /**
     * Zone ICU does not know (yet) → listed zone with the same clock; empty once ICU has caught up
     *
     * @return array<string, string>
     */
    public static function newerThanIcu(): array
    {
        return array_filter(
            self::SAME_CLOCK,
            static fn (string $sameClock, string $zone): bool => self::isListed($zone) === false && self::isListed($sameClock),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    public static function isListed(string $value): bool
    {
        return isset(self::listed()[$value]);
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return array_keys(self::listed());
    }

    /**
     * A zone younger than ICU stands here as the one of the same clock (Mexico has America/Denver for Ciudad Juárez), so
     * an organiser there finds their clock among the country's zones.
     *
     * @return list<string> the listed zones of a country by name (its two letters, any case), none for an unknown code
     */
    public static function ofCountry(null|string $countryCode): array
    {
        if ($countryCode === null || preg_match('/^[a-z]{2}$/i', $countryCode) !== 1) {
            return [];
        }

        try {
            $zones = \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, strtoupper($countryCode));
        } catch (\ValueError) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(self::known(...), $zones))));
    }

    /**
     * The one zone to read a country in while nobody said which: CountryCode::defaultTimezone() when it is one of the
     * country's own, else its first zone by name (defaultTimezone() answers Prague for a country it does not name, and
     * a neighbour's zone for some: Greenland, Hong Kong). Null for no country.
     */
    public static function mainOf(null|string $countryCode): null|string
    {
        $zones = self::ofCountry($countryCode);
        $main = CountryCode::fromCode($countryCode)?->defaultTimezone();

        return in_array($main, $zones, true) ? $main : $zones[0] ?? null;
    }

    /**
     * Whose days a player's lists are cut by: their time zone, else their country's main zone, else UTC
     */
    public static function daysOf(null|string $timezone, null|string $countryCode): DateTimeZone
    {
        return self::clockOf($timezone, $countryCode) ?? new DateTimeZone('UTC');
    }

    /**
     * The clock on a player's wall: as daysOf(), but null while neither their zone nor their country is known - for an
     * hour of the day, which UTC would only make up
     */
    public static function clockOf(null|string $timezone, null|string $countryCode): null|DateTimeZone
    {
        $zone = self::normalize($timezone) ?? self::mainOf($countryCode);

        return $zone === null ? null : new DateTimeZone($zone);
    }

    /**
     * Alias → listed identifier, for the settings field to preselect what a browser reports under an old name.
     *
     * @return array<string, string>
     */
    public static function aliases(): array
    {
        if (self::$aliases !== null) {
            return self::$aliases;
        }

        $aliases = self::newerThanIcu();

        foreach (self::all() as $identifier) {
            $count = IntlTimeZone::countEquivalentIDs($identifier);

            for ($index = 0; $index < $count; $index++) {
                $equivalent = IntlTimeZone::getEquivalentID($identifier, $index);

                // The first listed zone of a group wins, so the answer never depends on iteration luck
                if ($equivalent !== '' && !self::isListed($equivalent) && !isset($aliases[$equivalent])) {
                    $aliases[$equivalent] = $identifier;
                }
            }
        }

        return self::$aliases = $aliases;
    }

    /**
     * Zone → lowercase country code (`Europe/Prague` → `cz`), aliases included (`Asia/Calcutta` → `in`), from the tz
     * database's zone.tab. Zones of no country (`UTC`, `Etc/*`) are left out. The profile's country field guesses from
     * it (templates/_country_field.html.twig): a device's time zone says where the player lives far more reliably than
     * the browser's language (plenty of Czechs browse in en-US). A zone ICU does not know yet keeps its own country
     * (`America/Ciudad_Juarez` → `mx`), not the one of the zone lent to it.
     *
     * @return array<string, string>
     */
    public static function countryCodes(): array
    {
        if (self::$countryCodes !== null) {
            return self::$countryCodes;
        }

        $countries = [];

        foreach ([...self::all(), ...array_keys(self::newerThanIcu())] as $identifier) {
            $code = (new \DateTimeZone($identifier))->getLocation()['country_code'] ?? '??';

            if (preg_match('/^[A-Z]{2}$/', $code) === 1) {
                $countries[$identifier] = strtolower($code);
            }
        }

        foreach (self::aliases() as $alias => $identifier) {
            if (isset($countries[$identifier]) && !isset($countries[$alias])) {
                $countries[$alias] = $countries[$identifier];
            }
        }

        return self::$countryCodes = $countries;
    }

    /**
     * @return array<string, true>
     */
    private static function listed(): array
    {
        return self::$listed ??= array_fill_keys(array_filter(\DateTimeZone::listIdentifiers(), self::isKnownToIcu(...)), true);
    }

    private static function isKnownToIcu(string $identifier): bool
    {
        return IntlTimeZone::createTimeZone($identifier)->getID() !== 'Etc/Unknown';
    }
}
