<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;

/**
 * No zone reaches a formatter that ICU does not know (docs/features/player-timezone.md "PHP and ICU"). Nothing here
 * names what the ICU of this machine knows: the same tests hold on an older and on a newer one.
 */
final class TimezoneIdentifierTest extends TestCase
{
    // Zones the tz database got in 2022 and 2025, with the older one that keeps their clock
    private const array YOUNG_ZONES = [
        'America/Ciudad_Juarez' => 'America/Denver',
        'America/Coyhaique' => 'America/Punta_Arenas',
    ];

    public function testEveryListedZoneCanBePrinted(): void
    {
        $zones = TimezoneIdentifier::all();
        self::assertGreaterThan(400, count($zones));

        foreach ($zones as $zone) {
            self::assertPrints($zone);
        }
    }

    public function testEveryZoneTakenFromACountryCanBePrinted(): void
    {
        foreach (CountryCode::cases() as $country) {
            self::assertPrints(RoundTimezone::resolve(null, $country->name));

            $zones = TimezoneIdentifier::ofCountry($country->name);
            self::assertSame($zones, LeagueWizardTimezones::ofCountry($country->name));

            foreach ($zones as $zone) {
                self::assertTrue(TimezoneIdentifier::isListed($zone), $zone);
            }

            if ($zones !== []) {
                self::assertPrints($zones[0]);
            }

            // The wizards' answer: the country's default when it is one of its own zones, else its first one
            $default = RoundTimezone::resolve(null, $country->name);
            $main = in_array($default, $zones, true) ? $default : $zones[0] ?? null;
            self::assertSame($main, TimezoneIdentifier::mainOf($country->name), $country->name);
            self::assertSame($main, LeagueWizardTimezones::defaultOf($country->name), $country->name);
        }

        self::assertContains('America/Santiago', TimezoneIdentifier::ofCountry('CL'));
        self::assertSame([], TimezoneIdentifier::ofCountry('xyz'));
        self::assertSame([], TimezoneIdentifier::ofCountry(null));
    }

    /**
     * Home's hours and days: the viewer's own zone, else their country's main one - never its first by name, which is
     * Hawaii's side for the USA and the Pacific coast for Russia
     */
    #[TestWith(['us', null, 'America/New_York'])]
    #[TestWith(['ru', null, 'Europe/Moscow'])]
    #[TestWith(['pt', null, 'Europe/Lisbon'])]
    #[TestWith(['cl', null, 'America/Santiago'])]
    #[TestWith(['cz', null, 'Europe/Prague'])]
    // No main zone of its own is named for Greenland: its first by name
    #[TestWith(['gl', null, 'America/Danmarkshavn'])]
    #[TestWith([null, null, 'UTC'])]
    #[TestWith(['us', 'America/Los_Angeles', 'America/Los_Angeles'])]
    #[TestWith(['us', 'America/Adak', 'America/Adak'])]
    #[TestWith(['us', 'Mars/Base', 'America/New_York'])]
    public function testHomeReadsTheMainZoneOfTheCountryWithoutAnOwnOne(null|string $country, null|string $own, string $zone): void
    {
        self::assertSame($zone, HomeFeedReader::zoneOf(self::viewer($country, $own))->getName());
    }

    public function testAGuestsHomeIsInUtc(): void
    {
        self::assertSame('UTC', HomeFeedReader::zoneOf(null)->getName());
    }

    public function testTheClockOfAYoungZoneIsAmongItsCountrysZones(): void
    {
        foreach (['mx' => 'America/Ciudad_Juarez', 'cl' => 'America/Coyhaique'] as $country => $zone) {
            $zones = LeagueWizardTimezones::ofCountry($country);

            // An organiser there may choose it in the wizards, which take only the country's zones
            self::assertContains(TimezoneIdentifier::known($zone), $zones);
            self::assertSame(array_values(array_unique($zones)), $zones);
        }
    }

    public function testAYoungZoneBecomesOneThatPrintsWithTheSameClock(): void
    {
        foreach (self::YOUNG_ZONES as $zone => $sameClock) {
            $known = TimezoneIdentifier::normalize($zone);

            // Itself once ICU has caught up
            self::assertContains($known, [$zone, $sameClock]);
            self::assertSame($known, TimezoneIdentifier::known($zone));
            // A stored one is read the same way, never as its country's or the fallback's clock
            self::assertSame($known, RoundTimezone::resolve($zone, 'cz'));
            self::assertPrints($known);

            if ($known !== $zone) {
                // The settings field preselects by this map what the browser reports
                self::assertSame($sameClock, TimezoneIdentifier::aliases()[$zone] ?? null);
                self::assertNotContains($zone, TimezoneIdentifier::all());
            }

            for ($day = new DateTimeImmutable('2025-06-01 12:00:00', new DateTimeZone('UTC')); $day->format('Y') < '2030'; $day = $day->modify('+1 week')) {
                self::assertSame(
                    new DateTimeZone($zone)->getOffset($day),
                    new DateTimeZone($sameClock)->getOffset($day),
                    sprintf('%s and %s do not keep the same clock any more (%s)', $zone, $sameClock, $day->format('Y-m-d')),
                );
            }
        }
    }

    /**
     * Contained, not equal: with an ICU that knows them all nothing is left over
     */
    public function testEveryZoneOnlyPhpKnowsHasOneOfTheSameClock(): void
    {
        self::assertSame(
            [],
            array_values(array_diff(\DateTimeZone::listIdentifiers(), TimezoneIdentifier::all(), array_keys(TimezoneIdentifier::newerThanIcu()))),
            'PHP lists these zones and the ICU of this image does not know them, so a player or a round there would quietly get the main zone of the country. Add each to TimezoneIdentifier::SAME_CLOCK with an older zone that keeps the same clock.',
        );
    }

    public function testAYoungZoneKeepsItsOwnCountry(): void
    {
        $countries = TimezoneIdentifier::countryCodes();

        self::assertSame('mx', $countries['America/Ciudad_Juarez'] ?? null);
        self::assertSame('cl', $countries['America/Coyhaique'] ?? null);
        self::assertSame('us', $countries['America/Denver'] ?? null);
    }

    public function testWhatIsNoZoneStaysNone(): void
    {
        self::assertNull(TimezoneIdentifier::known(null));
        self::assertNull(TimezoneIdentifier::known('Mars/Base'));
        self::assertNull(TimezoneIdentifier::normalize('Mars/Base'));
    }

    public function testNothingElseReadsPhpsOwnList(): void
    {
        $readers = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            assert($file instanceof \SplFileInfo);

            if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'listIdentifiers(')) {
                $readers[] = $file->getFilename();
            }
        }

        self::assertSame(['TimezoneIdentifier.php'], $readers, 'PHP lists zones ICU may not know, and printing one fails: ask TimezoneIdentifier (isListed(), all(), ofCountry()).');
    }

    private static function viewer(null|string $country, null|string $timezone): PlayerProfile
    {
        return new PlayerProfile(
            playerId: '018d0000-0000-0000-0000-000000000004',
            userId: null,
            playerName: 'Test',
            email: null,
            country: $country,
            city: null,
            code: 'test',
            favoritePlayers: [],
            avatar: null,
            bio: null,
            facebook: null,
            instagram: null,
            twitch: null,
            stripeCustomerId: null,
            locale: null,
            membershipEndsAt: null,
            activeMembership: false,
            puzzleCollectionVisibility: CollectionVisibility::Private,
            unsolvedPuzzlesVisibility: CollectionVisibility::Private,
            wishListVisibility: CollectionVisibility::Private,
            lendBorrowListVisibility: CollectionVisibility::Private,
            solvedPuzzlesVisibility: CollectionVisibility::Private,
            timezone: $timezone,
        );
    }

    private static function assertPrints(string $zone): void
    {
        // Throws for a zone ICU does not know
        $formatter = new IntlDateFormatter('en', IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, new DateTimeZone($zone));

        self::assertNotFalse($formatter->format(new DateTimeImmutable('2026-12-26 12:00:00', new DateTimeZone('UTC'))), $zone);
    }
}
