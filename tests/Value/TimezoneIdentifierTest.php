<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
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
        }

        self::assertContains('America/Santiago', TimezoneIdentifier::ofCountry('CL'));
        self::assertSame([], TimezoneIdentifier::ofCountry('xyz'));
        self::assertSame([], TimezoneIdentifier::ofCountry(null));
        self::assertSame('UTC', HomeFeedReader::zoneOf(null)->getName());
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

    private static function assertPrints(string $zone): void
    {
        // Throws for a zone ICU does not know
        $formatter = new IntlDateFormatter('en', IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, new DateTimeZone($zone));

        self::assertNotFalse($formatter->format(new DateTimeImmutable('2026-12-26 12:00:00', new DateTimeZone('UTC'))), $zone);
    }
}
