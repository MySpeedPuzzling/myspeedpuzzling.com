<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The leaderboards open on the MSP Rating; the old Times overview's paths move for good (docs/features/leaderboards.md)
 */
final class LadderControllerTest extends WebTestCase
{
    public function testTheLadderMovedToTheRating(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/ladder');

        self::assertResponseStatusCodeSame(301);
        self::assertResponseRedirects('/en/msp-rating');
    }

    public function testACountrysOverviewMovedToItsRecords(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/ladder/country/cz');

        self::assertResponseStatusCodeSame(301);
        self::assertResponseRedirects('/en/ladder/solo/500-pieces/country/cz');
    }

    public function testAnUnknownCountryIsNotFound(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/ladder/country/xx');

        self::assertResponseStatusCodeSame(404);
    }
}
