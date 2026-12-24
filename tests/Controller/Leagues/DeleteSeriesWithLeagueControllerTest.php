<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A series that is a league's home is not deleted - the organiser gets a warning, not an error page
 * (docs/features/leagues/README.md "Homes").
 */
final class DeleteSeriesWithLeagueControllerTest extends WebTestCase
{
    public function testTheSeriesStaysAndTheOrganiserIsTold(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $connection = self::getContainer()->get(Connection::class);

        // The menu was opened before the series became the league's home
        $connection->executeStatement('UPDATE league SET series_id = :other WHERE series_id = :id', ['other' => EventsPageFixture::SERIES_HARBOR_NIGHTS, 'id' => LeagueFixture::SERIES_BROOKFIELD]);
        $crawler = $this->menu($browser, 'series', LeagueFixture::SERIES_BROOKFIELD);
        $token = (string) $crawler->filter('form[data-delete] input[name="_token"]')->attr('value');
        $connection->executeStatement('UPDATE league SET series_id = :id WHERE series_id = :other', ['other' => EventsPageFixture::SERIES_HARBOR_NIGHTS, 'id' => LeagueFixture::SERIES_BROOKFIELD]);

        $browser->request('POST', '/en/delete-series/' . LeagueFixture::SERIES_BROOKFIELD, ['_token' => $token, 'return' => '/en/events']);
        self::assertResponseRedirects('/en/events');
        $browser->followRedirect();
        self::assertSelectorTextContains('[data-flash="warning"]', 'The series still has a league');
        self::assertEquals(1, $connection->fetchOne('SELECT COUNT(*) FROM competition_series WHERE id = :id', ['id' => LeagueFixture::SERIES_BROOKFIELD]));
    }

    public function testTheMenusAndTheDetailsSayWhyInsteadOfAsking(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $series = LeagueFixture::SERIES_BROOKFIELD;

        $crawler = $this->menu($browser, 'series', $series);
        self::assertStringContainsString('The series still has a league', $crawler->filter('[data-cannot-delete]')->text());
        self::assertCount(0, $crawler->filter('form[action$="/delete-series/' . $series . '"]'));

        foreach (['manage-series', 'edit-series'] as $page) {
            $crawler = $browser->request('GET', '/en/' . $page . '/' . $series);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('[data-cannot-delete]'), $page);
            self::assertCount(0, $crawler->filter('form[action$="/delete-series/' . $series . '"]'), $page);
        }

        self::assertStringContainsString('The series still has a league', $crawler->filter('[data-series-delete-note]')->text());
    }

    public function testAnOrganizationWithOnlyALeagueCannotBeDeletedEither(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $connection = self::getContainer()->get(Connection::class);
        $organization = OrganizationFixture::ORGANIZATION_MAPLE_PENDING;
        $connection->executeStatement('UPDATE competition_series SET organization_id = NULL WHERE organization_id = :id', ['id' => $organization]);
        $connection->executeStatement('UPDATE competition SET organization_id = NULL WHERE organization_id = :id', ['id' => $organization]);

        self::assertCount(1, $this->menu($browser, 'organization', $organization)->filter('form[data-delete]'));

        $connection->executeStatement('UPDATE league SET organization_id = :id WHERE id = :league', ['id' => $organization, 'league' => LeagueFixture::LEAGUE_RIVERBEND]);

        self::assertCount(0, $this->menu($browser, 'organization', $organization)->filter('form[data-delete]'));
        $crawler = $browser->request('GET', '/en/edit-organization/' . $organization);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('series, events or leagues', $crawler->filter('[data-delete-card]')->text());
        self::assertCount(0, $crawler->filter('[data-delete-card] form'));
    }

    private function menu(KernelBrowser $browser, string $kind, string $id): Crawler
    {
        $crawler = $browser->request('GET', '/en/event-actions/' . $kind . '/' . $id, server: ['HTTP_TURBO_FRAME' => 'event-manage-menu']);
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
