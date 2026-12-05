<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\NetworkRegion;

/**
 * The continent a navigation timing sample is counted under (NativeNavTimingController)
 */
final class NetworkRegionTest extends TestCase
{
    public function testEveryCountryIsInExactlyOneRegion(): void
    {
        $unplaced = [];

        foreach (CountryCode::cases() as $country) {
            $regions = array_filter(NetworkRegion::cases(), static fn (NetworkRegion $region): bool => in_array($country, $region->countries(), true));
            self::assertLessThanOrEqual(1, count($regions), "{$country->name} is in more than one region");

            if ($regions === []) {
                $unplaced[] = $country->name;
            }
        }

        self::assertSame(['aq', 'bv'], $unplaced, 'Only the uninhabited are left to unknown');
    }

    public function testTheResearchBuckets(): void
    {
        self::assertSame(NetworkRegion::Europe, NetworkRegion::forCountry(CountryCode::cz));
        self::assertSame(NetworkRegion::Europe, NetworkRegion::forCountry(CountryCode::gb));
        self::assertSame(NetworkRegion::NorthAmerica, NetworkRegion::forCountry(CountryCode::us));
        self::assertSame(NetworkRegion::NorthAmerica, NetworkRegion::forCountry(CountryCode::ca));
        self::assertSame(NetworkRegion::LatinAmerica, NetworkRegion::forCountry(CountryCode::br));
        self::assertSame(NetworkRegion::Oceania, NetworkRegion::forCountry(CountryCode::au));
        self::assertSame(NetworkRegion::Oceania, NetworkRegion::forCountry(CountryCode::nz));
        self::assertSame(NetworkRegion::Asia, NetworkRegion::forCountry(CountryCode::jp));
        self::assertSame(NetworkRegion::MiddleEastAfrica, NetworkRegion::forCountry(CountryCode::il));
        self::assertSame(NetworkRegion::MiddleEastAfrica, NetworkRegion::forCountry(CountryCode::za));
        self::assertSame(NetworkRegion::Unknown, NetworkRegion::forCountry(CountryCode::aq));
    }

    public function testThePlayersCountryFirstThenTheirTimeZone(): void
    {
        self::assertSame(NetworkRegion::Europe, NetworkRegion::forPlayer(CountryCode::de, 'Australia/Sydney'));
        self::assertSame(NetworkRegion::Oceania, NetworkRegion::forPlayer(null, 'Australia/Sydney'));
        self::assertSame(NetworkRegion::NorthAmerica, NetworkRegion::forPlayer(null, 'America/Chicago'));
        self::assertSame(NetworkRegion::LatinAmerica, NetworkRegion::forPlayer(null, 'America/Sao_Paulo'));
        self::assertSame(NetworkRegion::Unknown, NetworkRegion::forPlayer(null, 'UTC'));
        self::assertSame(NetworkRegion::Unknown, NetworkRegion::forPlayer(null, 'Not/A_Zone'));
        self::assertSame(NetworkRegion::Unknown, NetworkRegion::forPlayer(null, null));
    }
}
