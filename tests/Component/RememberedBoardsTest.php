<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\ClonesSolvingTimes;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LeaderboardSeeding;
use SpeedPuzzling\Web\Tests\LiveComponentBrowserRequests;
use SpeedPuzzling\Web\Tests\LoadsAsTheBrowser;
use SpeedPuzzling\Web\Tests\RememberedFiltersRequests;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Remember my filters" on a puzzle's times, the MSP Rating and Insights (docs/design-system/filters.md): filtered, they look like the
 * whole, so the line about last time is always there. The browser's part: RememberedListsScriptTest.
 */
final class RememberedBoardsTest extends WebTestCase
{
    use ClonesSolvingTimes;
    use LeaderboardSeeding;
    use LiveComponentBrowserRequests;
    use LoadsAsTheBrowser;
    use RememberedFiltersRequests;

    private const string TIMES = '/en/puzzle/' . PuzzleFixture::PUZZLE_6000;

    /** list => address, component, the filters as the models of the page, as the address says them, what changes with them */
    private const array LISTS = [
        'times' => [self::TIMES, 'PuzzleTimes', ['country' => 'de', 'onlyFirstTries' => true], 'first_try=1&country=de', '#puzzle-times .times-row'],
        'rating' => ['/en/msp-rating', 'MspRatingLadder', ['country' => 'de'], 'country=de', '.board-row'],
        'insights' => ['/en/insights', 'Insights', ['when' => 'all', 'pieces' => '500'], 'period=all&pieces=500', '[data-testid="insights-count"]'],
    ];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $solvers = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_6000, 6, firstAttempt: true);
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET country = CASE WHEN code IN ('leaderboard1', 'leaderboard2') THEN 'de' ELSE 'fr' END WHERE code LIKE 'leaderboard%'");

        foreach ($solvers as $index => $playerId) {
            $database->executeStatement(
                'INSERT INTO player_elo (id, player_id, pieces_count, elo_rating, computed_at) VALUES (:id, :playerId, 500, :rating, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'playerId' => $playerId, 'rating' => 2 - $index / 10],
                ['rating' => ParameterType::STRING],
            );
        }

        foreach ([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR] as $playerId) {
            /** @var list<string> $times */
            $times = $database->fetchFirstColumn("SELECT id::text FROM puzzle_solving_time WHERE player_id = ? AND puzzling_type = 'solo' AND seconds_to_solve > 0 ORDER BY id", [$playerId]);

            for ($i = 0; $i < 20; $i++) {
                $this->cloneSolvingTime($times[$i % count($times)], ['days_ago' => $i * 30 + 1, 'seconds_to_solve' => 1800 + $i]);
            }
        }
    }

    public function testABoardOpensWithWhatWasKeptAndAlwaysSaysSo(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (self::LISTS as $name => [$url, , $models, $chosen]) {
            $whole = $this->visit($name);
            $all = $this->shown($name, $whole);
            self::assertSame(['chosen' => '', 'private' => null, 'opened' => false, 'typed' => false], $this->state($whole), $name);
            self::assertSame(['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'list' => $name, 'seen' => ['newest' => '', 'rows' => 0]], json_decode((string) $whole->filter('[data-remembers]')->attr('data-remembers'), true));
            self::assertNull($whole->filter('[data-remembers]')->attr('checked'), 'Off until they switch it on');
            self::assertCount(1, $whole->filter('script[data-always-said] + .opens-later-shapes'), $name);
            self::assertCount(1, $this->client->getCrawler()->filter('[data-controller="remembered-list"] [data-live-name-value="' . self::LISTS[$name][1] . '"]'), $name);

            $this->client->setServerParameter('HTTP_X_LIVE_URL', $url);
            $left = $this->list($name, $this->browserLiveRequest($this->client, $whole, updated: $models));
            $filtered = $this->shown($name, $left);
            self::assertNotSame($all, $filtered, $name);
            self::assertSame(['chosen' => $chosen, 'private' => null, 'opened' => false, 'typed' => false], $this->state($left), $name);
            self::assertCount(0, $left->filter('[data-testid="remembered-note"]'), 'Their own choice now');
            parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('X-Live-Url'), PHP_URL_QUERY), $inAddress);
            parse_str($chosen, $said);
            // What is off stands there as "0" or empty, the script passes over it
            self::assertEquals($said, array_filter($inAddress, static fn (mixed $value): bool => $value !== '' && $value !== '0'), 'The address says it with the same words, or the browser would not know them again');

            // A visit inside the site
            $opened = $this->visit($name, $this->entry($chosen));
            self::assertSame($filtered, $this->shown($name, $opened), $name);
            self::assertTrue($this->state($opened)['opened']);
            $this->assertSaid($name, $opened);

            // A page the browser loaded itself asks once more; its selects still say what the page had
            $asked = $this->list($name, $this->browserLiveRequest($this->client, $whole, updated: ['toOpen' => json_encode($this->entry($chosen), JSON_THROW_ON_ERROR)] + ($name === 'insights' ? ['when' => '3m'] : [])));
            self::assertSame($filtered, $this->shown($name, $asked), $name);
            $this->assertSaid($name, $asked);

            // Loaded again: the address has the filters, the line is asked for
            $again = $this->list($name, $this->client->request('GET', $url . '?' . $chosen));
            self::assertCount(0, $again->filter('[data-testid="remembered-note"]'), 'A link with a filter is not from last time');
            $again = $this->list($name, $this->browserLiveRequest($this->client, $again, updated: ['toOpen' => json_encode($this->entry($chosen), JSON_THROW_ON_ERROR)]));
            self::assertSame($filtered, $this->shown($name, $again), $name);
            $this->assertSaid($name, $again);

            // By a cookie it is all in the first answer: a new visit, a reload, a pull to refresh at the address without them
            foreach ([[$url, false], [$url . '?' . $chosen, true], [$url, true]] as [$address, $isAgain]) {
                $loaded = $this->list($name, $this->loadedByTheBrowser($this->client, $address, $name, $this->entry($chosen), $isAgain));
                self::assertSame($filtered, $this->shown($name, $loaded), $address);
                $this->assertSaid($name, $loaded);
            }

            // Back: with the line, or the rows would stand higher by it
            $kept = json_decode((string) $opened->filterXPath('descendant-or-self::*[@data-kept-rows]')->attr('data-kept-rows'), true, flags: JSON_THROW_ON_ERROR);
            $back = $this->list($name, $this->client->request('GET', $url . '?' . $chosen, server: self::header([$kept])));
            self::assertSame($filtered, $this->shown($name, $back), $name);
            $this->assertSaid($name, $back);
            $another = $this->list($name, $this->client->request('GET', $url, server: self::header([$kept])));
            self::assertCount(0, $another->filter('[data-testid="remembered-note"]'), 'Another list than the one that was left');

            // "Clear all"
            $cleared = $this->list($name, $this->browserLiveRequest($this->client, $opened, $name === 'times' ? 'resetFilters' : 'clearFilters'));
            self::assertFalse($this->state($cleared)['opened']);
            self::assertSame($name === 'insights' ? 'period=all' : '', $this->state($cleared)['chosen']);
            self::assertCount(0, $cleared->filter('[data-testid="remembered-note"]'), $name);
        }
    }

    public function testTheAppsHaveTheLineToo(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->assertTheAppsHaveTheLine($this->client, array_column(self::LISTS, 0));
    }

    public function testAMembershipThatEndedDropsItsFiltersWithoutAWord(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);

        foreach (['times', 'rating'] as $name) {
            $whole = $this->visit($name);
            $opened = $this->visit($name, $this->entry(self::LISTS[$name][3], PlayerFixture::PLAYER_REGULAR));
            self::assertSame($this->shown($name, $whole), $this->shown($name, $opened), $name);
            self::assertCount(0, $this->client->getCrawler()->filter('[data-remembers], [data-remembered-list-target], .opens-later-shapes, [data-controller~="remembered-list"], [data-testid="remembered-note"]'), $name);
        }

        // Insights has a free filter too: that one stays, and the line with it
        $insights = $this->visit('insights', $this->entry('period=all&pieces=500&unboxed=only', PlayerFixture::PLAYER_REGULAR));
        self::assertSame(['pieces' => '500'], $this->said($insights));
        $this->assertSaid('insights', $insights);
        self::assertCount(0, $insights->filter('.ins-filters__stripped'), 'They asked for nothing now');

        $nothingLeft = $this->visit('insights', $this->entry('period=all&unboxed=only', PlayerFixture::PLAYER_REGULAR));
        self::assertSame([], $this->said($nothingLeft));
        self::assertCount(0, $nothingLeft->filter('.ins-filters__stripped, [data-testid="remembered-note"]'));
    }

    public function testNobodyElseGetsThem(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (self::LISTS as $name => [, , , $chosen]) {
            self::assertSame('', $this->state($this->visit($name, $this->entry($chosen, PlayerFixture::PLAYER_REGULAR)))['chosen'], $name);
            self::assertSame('', $this->state($this->visit($name, $this->entry('country[]=de&first_try[]=1&period[]=all&brands=x&onlyFavorites[]=1')))['chosen'], $name);
        }

        $this->client->request('GET', '/logout');
        $this->client->getCookieJar()->clear();

        foreach (['times', 'rating'] as $name) {
            $guest = $this->visit($name);
            self::assertCount(0, $this->client->getCrawler()->filter('[data-remembers], [data-remembered-list-target], .opens-later-shapes, [data-controller~="remembered-list"]'), $name);
            self::assertSame($this->shown($name, $guest), $this->shown($name, $this->visit($name, $this->entry(self::LISTS[$name][3]))), $name);
        }
    }

    public function testAFewTimesAreAlwaysAllThere(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);
        self::getContainer()->get(Connection::class)->executeStatement("DELETE FROM puzzle_solving_time WHERE puzzle_id = ? AND player_id IN (SELECT id FROM player WHERE code IN ('leaderboard1', 'leaderboard2'))", [PuzzleFixture::PUZZLE_6000]);

        $few = $this->visit('times', $this->entry('country=de'));
        self::assertCount(4, $this->shown('times', $few));
        self::assertSame(['chosen' => '', 'private' => null, 'opened' => false, 'typed' => false], $this->state($few));
        self::assertCount(0, $few->filter('[data-remembers], .opens-later-shapes, [data-testid="remembered-note"]'), 'No filters there, so nothing to wait for');
    }

    public function testAnEmptyBoardSaysWhy(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (['times' => 'country=jp', 'rating' => 'country=jp', 'rating ' => 'country=jp&onlyFavorites=1'] as $name => $chosen) {
            $empty = $this->visit(trim($name), $this->entry($chosen));
            self::assertSame([], $this->shown(trim($name), $empty), $name);
            self::assertStringContainsString(str_contains($chosen, '&') ? 'They are on from last time.' : 'It is on from last time.', $empty->filter('.nothing-here')->text(), $name);
            self::assertCount(0, $empty->filter('[data-testid="remembered-note"]'), 'Said once');
        }
    }

    public function testATypedSearchIsNotKeptAndTheOtherTabHasTheSameFilters(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);

        $opened = $this->visit('rating', $this->entry('country=de'));
        $searched = $this->list('rating', $this->browserLiveRequest($this->client, $opened, updated: ['search' => 'Leaderboard']));
        self::assertSame(['chosen' => 'country=de', 'private' => null, 'opened' => true, 'typed' => false], $this->state($searched));
        $this->assertSaid('rating', $searched);

        $opened = $this->visit('times', $this->entry('country=de&mine=1'));
        $pairs = $this->list('times', $this->browserLiveRequest($this->client, $opened, 'changeResultsCategory', args: ['category' => 'duo']));
        self::assertSame(['country' => 'de', 'mine' => '1'], array_reverse($this->said($pairs)));
        self::assertTrue($this->state($pairs)['opened']);
    }

    /** Before the first row, once */
    private function assertSaid(string $name, Crawler $list): void
    {
        self::assertCount(1, $list->filter('[data-testid="remembered-note"]'), $name);
        self::assertCount(0, $list->filter('.ls-list [data-testid="remembered-note"]'), $name);
        self::assertCount(1, $list->filter('.filter-place [data-testid="remembered-note"]'), $name);
    }

    private function visit(string $name, mixed $entry = null): Crawler
    {
        return $this->list($name, $this->client->request('GET', self::LISTS[$name][0], server: $entry === null ? [] : self::header([['of' => $name, 'opens' => $entry]])));
    }

    private function list(string $name, Crawler $page): Crawler
    {
        self::assertResponseIsSuccessful();
        $list = $page->filter('[data-live-name-value="' . self::LISTS[$name][1] . '"]');
        self::assertCount(1, $list);

        return $list;
    }

    /**
     * @return list<string>
     */
    private function shown(string $name, Crawler $list): array
    {
        return $list->filter(self::LISTS[$name][4])->each(static fn (Crawler $row): string => $row->attr('id') ?? $row->text());
    }
}
