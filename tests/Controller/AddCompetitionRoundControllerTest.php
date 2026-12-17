<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AddCompetitionRoundControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);

        $this->assertResponseRedirects();
    }

    public function testMaintainerCanAccessPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);

        $this->assertResponseIsSuccessful();
    }

    public function testNonMaintainerDenied(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_WJPC_2024);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testTheFirstRoundOfASeriesDateStartsInTheZoneOfItsLatestRound(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        // Riverbend is in the US: without a round anywhere the country decides, not the series' usual zone
        $crawler = $browser->request('GET', '/en/add-event-round/' . OrganizationFixture::EDITION_LANTERN_DRAFT);
        self::assertResponseIsSuccessful();
        self::assertNotSame('America/Chicago', $crawler->filter('select[name$="[timezone]"] option[selected]')->attr('value'));

        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, timezone) VALUES ('018d0042-0000-0000-0000-0000000000f1', :competition, 'Solo', 60, " . TestClock::SQL_NOW . " + INTERVAL '22 days', 'solo', 'America/Chicago')",
            ['competition' => OrganizationFixture::EDITION_LANTERN_1],
        );
        $crawler = $browser->request('GET', '/en/add-event-round/' . OrganizationFixture::EDITION_LANTERN_DRAFT);
        self::assertSame('America/Chicago', $crawler->filter('select[name$="[timezone]"] option[selected]')->attr('value'));
    }
}
