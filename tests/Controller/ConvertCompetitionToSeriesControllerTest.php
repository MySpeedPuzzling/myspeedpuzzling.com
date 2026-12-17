<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ConvertCompetitionToSeriesControllerTest extends WebTestCase
{
    private const string PATH = '/en/convert-to-series/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE;

    public function testAnonymousUserIsRedirected(): void
    {
        $browser = self::createClient();
        $browser->request('POST', self::PATH);

        $this->assertResponseRedirects();
    }

    public function testMaintainerCanConvert(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // The menu offers it while the event waits for its approval
        $crawler = $browser->request('GET', '/en/manage-event/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $browser->submit($crawler->filter('[data-convert-to-series]')->form());

        $this->assertResponseRedirects();
        self::assertStringStartsWith('/en/manage-series/', (string) $browser->getResponse()->headers->get('Location'));
        self::assertNotNull(self::seriesId(CompetitionFixture::COMPETITION_UNAPPROVED));
    }

    public function testAdminCanConvert(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('POST', self::PATH, ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);

        $this->assertResponseRedirects();
        self::assertNotNull(self::seriesId());
    }

    /**
     * @param array<string, string> $parameters
     */
    #[TestWith([[], 'http://localhost'])]
    #[TestWith([['_token' => 'csrf-token'], 'https://evil.example'])]
    public function testWithoutAValidTokenNothingIsConverted(array $parameters, string $origin): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', self::PATH, $parameters, server: ['HTTP_ORIGIN' => $origin]);

        // Back on the event, in words
        $this->assertResponseRedirects('/en/manage-event/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        self::assertNull(self::seriesId());
        self::assertStringContainsString('nothing changed', $browser->followRedirect()->filter('main')->text());
    }

    private static function seriesId(string $competitionId = CompetitionFixture::COMPETITION_RECURRING_ONLINE): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT series_id FROM competition WHERE id = :id', ['id' => $competitionId]);
    }
}
