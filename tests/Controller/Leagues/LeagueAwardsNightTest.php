<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The awards night the league wizard keeps as a last week that does not count and has no nights: a league with results
 * reads the same with and without it, and the weeks page saves with it in place.
 */
final class LeagueAwardsNightTest extends WebTestCase
{
    private const string PAGE = '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG;

    public function testAnAwardsNightChangesNothingOnThePublicPages(): void
    {
        $browser = self::createClient();
        $before = $this->read($browser);
        self::assertNotSame(0, $before['columns']);

        $this->addAwardsNight($browser);

        self::assertSame($before, $this->read($browser));
    }

    public function testTheWeeksPageSavesWithTheAwardsNightInPlace(): void
    {
        $browser = self::createClient();
        $this->addAwardsNight($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS . '/weeks');
        self::assertResponseIsSuccessful();
        $browser->submit($crawler->filter('form')->reduce(static fn ($form): bool => $form->filter('input[value="Awards night"]')->count() > 0)->form());
        self::assertResponseRedirects();

        self::assertSame([['Awards night', '2027-03-09', false, 0]], $this->database()->fetchAllNumeric(
            'SELECT w.name, w.starts_on::date::text, w.counts, (SELECT COUNT(*) FROM league_week_round r WHERE r.week_id = w.id) FROM league_week w WHERE w.league_id = :id AND NOT w.counts',
            ['id' => LeagueFixture::LEAGUE_PAIRS],
        ));
    }

    /**
     * @return array{columns: int, texts: list<string>, json: mixed, embed: string}
     */
    private function read(KernelBrowser $browser): array
    {
        $page = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $browser->request('GET', '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $browser->getResponse()->getContent(), true);
        assert(is_array($json));
        unset($json['updatedAt'], $json['generatedAt']);
        $embed = $browser->request('GET', '/embed/league/' . LeagueFixture::LEAGUE_PAIRS . '/en');
        self::assertResponseIsSuccessful();

        return [
            'columns' => $page->filter('table thead th')->count(),
            'texts' => $page->filter('[data-league-state], .lg-progress-step, [data-league-fact], table, [data-league-phone-rows]')->each(static fn ($node): string => $node->text()),
            'json' => $json,
            'embed' => $embed->filter('body')->text(),
        ];
    }

    private function addAwardsNight(KernelBrowser $browser): void
    {
        $this->database()->insert('league_week', [
            'id' => Uuid::uuid7()->toString(),
            'league_id' => LeagueFixture::LEAGUE_PAIRS,
            'position' => 6,
            'name' => 'Awards night',
            'starts_on' => '2027-03-09',
            'counts' => 'false',
        ]);
        // As saving the league does: the public copies are read again
        $browser->getContainer()->get('cache.app')->clear();
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
