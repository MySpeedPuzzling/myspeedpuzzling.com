<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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

        $crawler = $browser->request('GET', '/en/event-actions/series/' . LeagueFixture::SERIES_BROOKFIELD, server: ['HTTP_TURBO_FRAME' => 'event-manage-menu']);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('details[data-delete] form input[name="_token"]')->attr('value');

        $browser->request('POST', '/en/delete-series/' . LeagueFixture::SERIES_BROOKFIELD, ['_token' => $token, 'return' => '/en/events']);
        self::assertResponseRedirects('/en/events');
        $browser->followRedirect();
        self::assertSelectorTextContains('.alert-warning', 'The series still has a league');

        $connection = self::getContainer()->get(Connection::class);
        self::assertEquals(1, $connection->fetchOne('SELECT COUNT(*) FROM competition_series WHERE id = :id', ['id' => LeagueFixture::SERIES_BROOKFIELD]));
    }
}
