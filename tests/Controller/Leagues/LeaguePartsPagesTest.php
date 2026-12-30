<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\LeagueReaderPartsTest;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A league shown in parts (docs/features/leagues/side-tables.md) on its surfaces: the page, the fragment, the embed, the
 * JSON, the organiser's overview and the settings - and a league that sets nothing has none of it.
 */
final class LeaguePartsPagesTest extends WebTestCase
{
    private const string PAGE = '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG;
    private const string FRAGMENT = '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS;
    private const string JSON = '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS;
    private const string EMBED = '/embed/league/' . LeagueFixture::LEAGUE_PAIRS;
    private const string MANAGE = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS;

    public function testALeagueWithoutPartsHasNoSwitcherAnywhere(): void
    {
        $browser = self::createClient();

        foreach ([self::PAGE, self::FRAGMENT, self::EMBED, self::PAGE . '?table=north&round=1'] as $url) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('[data-league-part]'), $url);
            self::assertCount(2, $crawler->filter('[data-league-table]'), $url);
        }

        $browser->request('GET', self::JSON);
        self::assertArrayNotHasKey('parts', self::json($browser));
    }

    public function testThePageShowsOnePartAtATime(): void
    {
        $browser = self::createClient();
        LeagueReaderPartsTest::sidesByVenue(self::getContainer()->get(Connection::class));

        // Everybody first: one table, and its dates
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSame(['All towns', 'North', 'South'], self::texts($crawler, '[data-league-part-link]'));
        self::assertSame('All towns', $crawler->filter('[data-league-part-link][aria-current]')->text());
        self::assertCount(1, $crawler->filter('[data-league-table]'));
        self::assertSame(['W1', 'W2', 'W3', 'W4'], self::texts($crawler, '[data-league-part-date] > span:first-child'));
        self::assertSame('9 Sept', $crawler->filter('[data-league-part-date] .lg-part-day')->first()->text(), 'the day people remember');
        self::assertSame('All towns', $crawler->filter('[data-league-division]')->text(), 'the table says whose it is');
        self::assertSame('visually-hidden', $crawler->filter('[data-league-division]')->attr('class'), 'the switch above says it already');
        self::assertStringEndsWith('?table=everybody', (string) $crawler->filter('[data-standing-live-url-value]')->attr('data-standing-live-url-value'));

        // One date of it: places among everybody with the time and the points - no season table
        $crawler = $browser->request('GET', self::PAGE . '?table=everybody&round=1');
        self::assertCount(0, $crawler->filter('[data-league-table]'));
        $rows = $crawler->filter('[data-league-week-row]');
        self::assertCount(8, $rows);
        self::assertSame('100', trim($rows->first()->filter('[data-league-week-value]')->text()));
        self::assertMatchesRegularExpression('/\d:\d\d/', $rows->first()->filter('[data-league-week-result]')->text());
        self::assertSame('W1', $crawler->filter('[data-league-part-dates] [aria-current] > span:first-child')->text());
        self::assertCount(0, $crawler->filter('[data-league-jump]'), 'a guest has no row');
        self::assertCount(1, $crawler->filter('.lg-parts > .seg-switch'), 'the sides are the switch, the dates pills');
        // Names open the player card on the page, not in the embed (its page has no script for it)
        self::assertGreaterThan(0, $rows->filter('a[data-player-card]')->count());
        $embed = $browser->request('GET', self::EMBED . '?table=everybody&round=1');
        self::assertCount(0, $embed->filter('[data-player-card]'));
        // The calm table is our own page's, on other sites the date keeps its look
        self::assertCount(1, $crawler->filter('.small-table-card > .small-table.lg-week-ranking'));
        self::assertCount(1, $embed->filter('.custom-table-wrapper > .custom-table.lg-week-ranking'));
        // A date nobody has published yet, or none at all = the season
        self::assertCount(1, $browser->request('GET', self::PAGE . '?table=everybody&round=5')->filter('[data-league-table]'));

        // A side: the league's divisions with its own teams only, no dates
        $crawler = $browser->request('GET', self::PAGE . '?table=north&round=1');
        self::assertSame('North', $crawler->filter('[data-league-part-link][aria-current]')->text());
        self::assertCount(2, $crawler->filter('[data-league-table]'));
        self::assertCount(0, $crawler->filter('[data-league-part-dates]'));
        self::assertStringContainsString('Corner Crew', $crawler->filter('[data-league-board]')->text());
        self::assertStringNotContainsString('Quick Corners', $crawler->filter('[data-league-board]')->text());
        self::assertSame('North · Competitive', $crawler->filter('[data-league-division]')->first()->text());
        self::assertSame('visually-hidden', $crawler->filter('[data-league-division]')->first()->attr('class'), 'the two switches above say it already');

        // An old link to a side that is gone opens the first part
        self::assertSame('All towns', $browser->request('GET', self::PAGE . '?table=nowhere')->filter('[data-league-part-link][aria-current]')->text());
        self::assertSame('All towns', $browser->request('GET', self::PAGE . '?table[]=north&round[]=1')->filter('[data-league-part-link][aria-current]')->text());
    }

    /**
     * Names too long for the switch: one button with the list, as for divisions. The embed keeps them in lines.
     */
    public function testLongNamesOfSidesAreOneButtonWithAList(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        LeagueReaderPartsTest::sidesByVenue($connection);
        $connection->executeStatement("UPDATE league_group SET name = name || ' of the River Valley' WHERE league_id = :league", ['league' => LeagueFixture::LEAGUE_PAIRS]);
        $names = ['All towns', 'North of the River Valley', 'South of the River Valley'];

        $parts = $browser->request('GET', self::PAGE)->filter('[data-league-part]');
        self::assertCount(0, $parts->filter('.seg-switch, .lg-part:not(.lg-part--date)'));
        self::assertSame($names, self::texts($parts, '.action-list .action-list-words'));
        self::assertStringContainsString('All towns', $parts->filter('[data-league-part-button]')->text());
        self::assertSame(['true', 'false'], $parts->filter('[data-league-part-step]')->each(static fn (Crawler $arrow): string => (string) $arrow->attr('aria-disabled')));
        self::assertGreaterThan(0, $parts->filter('.lg-part--date')->count(), 'the dates stay pills');

        // Every row and arrow is a link of its own that changes only the table
        $second = $parts->filter('[data-league-part-link]')->eq(1);
        self::assertSame($second->attr('href'), $parts->filter('[data-league-part-step="1"]')->attr('href'));
        self::assertSame(['standing-table'], array_values(array_unique($parts->filter('.lg-choice-row a')->each(static fn (Crawler $link): string => (string) $link->attr('data-turbo-frame')))));
        $north = $browser->request('GET', (string) $second->attr('href'))->filter('[data-league-part]');
        self::assertStringContainsString($names[1], $north->filter('[data-league-part-button]')->text());
        self::assertSame($names[1], $north->filter('[data-league-part-link][aria-current]')->filter('.action-list-words')->text());

        $embed = $browser->request('GET', self::EMBED);
        self::assertCount(0, $embed->filter('.lg-choice-row'));
        self::assertSame($names, self::texts($embed, '.lg-parts-list > [data-league-part-link]'));
    }

    /**
     * The heading of a part's table shows where the switches above it do not say all of it: one division has no switch.
     */
    public function testAPartWithOneDivisionNamesItAndTheEmbedKeepsItsHeadings(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        LeagueReaderPartsTest::sidesByVenue($connection);
        self::assertSame('h6 mb-2', $browser->request('GET', self::EMBED)->filter('[data-league-division]')->attr('class'));

        $connection->executeStatement('DELETE FROM league_entrant WHERE division_id = :division', ['division' => LeagueFixture::LEAGUE_DIVISION_RELAXED]);
        $connection->executeStatement('DELETE FROM league_division WHERE id = :division', ['division' => LeagueFixture::LEAGUE_DIVISION_RELAXED]);
        $heading = $browser->request('GET', self::PAGE . '?table=north')->filter('[data-league-division]');
        self::assertSame('North · Competitive', $heading->text());
        self::assertSame('h6 mb-2', $heading->attr('class'));
    }

    /**
     * Without tables of the sides the other part has no name of its own: "By division".
     */
    public function testEverybodyBesideTheDivisionsNamesBothParts(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        LeagueReaderPartsTest::sidesByVenue($connection);
        $connection->executeStatement("UPDATE league SET rules = rules - 'sideTables' WHERE id = :league", ['league' => LeagueFixture::LEAGUE_PAIRS]);

        foreach ([self::PAGE, self::EMBED] as $url) {
            $crawler = $browser->request('GET', $url . '?table=divisions');
            self::assertResponseIsSuccessful();
            self::assertEqualsCanonicalizing(['All towns', 'By division'], self::texts($crawler, '[data-league-part-link]'), $url);
            self::assertSame('By division · Competitive', $crawler->filter('[data-league-division]')->first()->text(), $url);
        }
    }

    /**
     * One town's results are out, another's are not: everybody's table says what it waits for, the town's own is complete.
     */
    public function testADateThatWaitsForAnotherSideSaysSoInTheTableOfEverybody(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        LeagueReaderPartsTest::sidesByVenue($connection);
        $connection->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :round', ['round' => LeagueFixture::round('b', 'competitive', 4)]);

        $notices = self::texts($browser->request('GET', self::PAGE . '?table=everybody'), '[data-league-pending]');
        self::assertContains('Week 4 is not in this table yet. It is added once all its nights are played and their results are published.', $notices);
        self::assertStringNotContainsString('Week 4', implode(' ', self::texts($browser->request('GET', self::PAGE . '?table=north'), '[data-league-pending]')));

        // The other side's event is not public: its night is not listed, and the week still waits for it
        $connection->executeStatement('UPDATE competition SET approved_at = NULL WHERE id = (SELECT competition_id FROM competition_round WHERE id = :round)', ['round' => LeagueFixture::round('b', 'competitive', 4)]);
        $everybody = $browser->request('GET', self::PAGE . '?table=everybody');
        self::assertContains('Week 4 is not in this table yet. It is added once all its nights are played and their results are published.', self::texts($everybody, '[data-league-pending]'));
    }

    public function testTheFragmentTheEmbedAndTheJsonAnswerThePartAskedFor(): void
    {
        $browser = self::createClient();
        LeagueReaderPartsTest::sidesByVenue(self::getContainer()->get(Connection::class));

        self::assertSame('South', $browser->request('GET', self::FRAGMENT . '?table=south')->filter('[data-league-part-link][aria-current]')->text());
        $embed = $browser->request('GET', self::EMBED . '?table=south&theme=dark');
        self::assertSame('South', $embed->filter('[data-league-part-link][aria-current]')->text());
        // It stays inside the iframe, in its theme, and its live updates fetch the same part
        self::assertSame('_self', $embed->filter('[data-league-part-link]')->first()->attr('target'));
        self::assertStringContainsString('theme=dark', (string) $embed->filter('[data-league-part-link]')->first()->attr('href'));
        self::assertStringContainsString('table=south', (string) $embed->filter('#standing-embed')->attr('data-url'));

        $browser->request('GET', self::JSON . '?table=everybody&round=1');
        $json = self::json($browser);
        self::assertSame('everybody', $json['part'] ?? null);
        self::assertSame([
            ['key' => 'everybody', 'kind' => 'everybody', 'name' => 'All towns'],
            ['key' => 'north', 'kind' => 'side', 'name' => 'North'],
            ['key' => 'south', 'kind' => 'side', 'name' => 'South'],
        ], $json['parts'] ?? null);
        self::assertIsArray($json['roundRanking'] ?? null);
        self::assertStringNotContainsString(LeagueFixture::LEAGUE_GROUP_NORTH, (string) $browser->getResponse()->getContent());
    }

    public function testTheOrganiserSeesTheSameParts(): void
    {
        $browser = self::createClient();
        LeagueReaderPartsTest::sidesByVenue(self::getContainer()->get(Connection::class));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::MANAGE . '?table=north');
        self::assertResponseIsSuccessful();
        self::assertSame(['All towns', 'North', 'South'], self::texts($crawler, '[data-league-part-link]'));
        self::assertSame('North', $crawler->filter('[data-league-part-link][aria-current]')->text());
        self::assertCount(0, $crawler->filter('[data-league-table] tr[data-league-row="' . LeagueFixture::ENTRANT_QUICK_CORNERS . '"]'));
    }

    public function testBothAreSetInTheLeaguesSettingsAndStoredOnlyWhenChosen(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $rules = static function () use ($connection): string {
            $stored = $connection->fetchOne('SELECT rules::text FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
            self::assertIsString($stored);

            return $stored;
        };
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::MANAGE . '/settings');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('All sides together', $crawler->filter('#rule-sideTables')->text());
        self::assertStringContainsString('No table of everybody', $crawler->filter('#rule-everybody')->text());
        self::assertSame(['none', 'league_scoring', 'own_points'], $crawler->filter('#rule-everybody input[type="radio"][name$="[key]"]')->each(static fn (Crawler $radio): string => (string) $radio->attr('value')), 'the default first');

        // Saved as it is: nothing of it is stored
        $form = $crawler->filter('form[name="league_settings_form"]')->form();
        $browser->submit($form);
        self::assertResponseRedirects();
        self::assertStringNotContainsString('sideTables', $rules());
        self::assertStringNotContainsString('everybody', $rules());

        $form = $browser->request('GET', self::MANAGE . '/settings')->filter('form[name="league_settings_form"]')->form([
            'league_settings_form[rules][sideTables]' => 'own',
            'league_settings_form[rules][everybody][key]' => 'own_points',
            'league_settings_form[rules][everybody][params][own_points][name]' => 'All towns',
            'league_settings_form[rules][everybody][params][own_points][table]' => '60, 40, 20',
        ]);
        $browser->submit($form);
        self::assertResponseRedirects();
        $stored = json_decode($rules(), true);
        self::assertIsArray($stored);
        self::assertSame('own', $stored['sideTables']);
        $everybody = $stored['everybody'] ?? null;
        self::assertIsArray($everybody);
        self::assertSame('own_points', $everybody['key']);
        self::assertIsArray($everybody['params']);
        self::assertSame([60, 40, 20], $everybody['params']['table']);

        $crawler = $browser->followRedirect();
        self::assertStringContainsString('Each side has its own tables', $crawler->filter('#rule-sideTables')->text());
        self::assertStringContainsString('Each side is ranked on its own', $crawler->filter('[data-league-rules-together]')->text());
        self::assertStringContainsString('All towns: one more table', $crawler->filter('[data-league-rules-together]')->text());
    }

    /**
     * @return list<string>
     */
    private static function texts(Crawler $crawler, string $selector): array
    {
        return $crawler->filter($selector)->each(static fn (Crawler $node): string => trim($node->text()));
    }

    /**
     * @return array<mixed>
     */
    private static function json(KernelBrowser $browser): array
    {
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertIsArray($json);

        return $json;
    }
}
