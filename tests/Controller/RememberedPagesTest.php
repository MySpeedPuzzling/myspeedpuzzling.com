<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LoadsAsTheBrowser;
use SpeedPuzzling\Web\Tests\RememberedFiltersRequests;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RememberedFiltersCookie;
use SpeedPuzzling\Web\Value\RememberedLists;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Remember my filters" on the pages whose address is their filters (docs/design-system/filters.md): the server's part. The browser's:
 * RememberedPagesScriptTest.
 */
final class RememberedPagesTest extends WebTestCase
{
    use LoadsAsTheBrowser;
    use RememberedFiltersRequests;

    private const string PAGE = '[data-controller~="remembered-page"]';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Every board is there for everybody who has something on it
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE player SET xp_total = 500, karma = 50, achievement_points = 20, country = CASE WHEN id = ? THEN 'cz' ELSE 'de' END", [PlayerFixture::PLAYER_WITH_STRIPE]);
    }

    /**
     * @return iterable<string, array{string, string, string, string}> the list, its address, what is kept, the address of that
     */
    public static function pages(): iterable
    {
        yield 'players' => ['players', '/en/puzzlers/all', 'scope=cz&active=1&period=all_time', '/en/puzzlers/all?scope=cz&active=1&period=all_time'];
        yield 'records' => ['records', '/en/ladder/solo/500-pieces', 'period=this-year&country=cz&first_try=1', '/en/ladder/solo/500-pieces/country/cz?period=this-year&first_try=1'];
        yield 'records of other pieces' => ['records', '/en/records?type=pairs&pieces=750', 'country=cz', '/en/records?type=pairs&pieces=750&country=cz'];
        yield 'level' => ['level', '/en/ladder/level', 'country=cz&period=month', '/en/ladder/level?country=cz&period=month'];
        yield 'achievement points' => ['achievement-points', '/en/ladder/achievement-points', 'country=cz&favorites=1', '/en/ladder/achievement-points?country=cz&favorites=1'];
        yield 'karma' => ['karma', '/en/ladder/karma', 'country=cz&kind=fixes&period=12m', '/en/ladder/karma?country=cz&kind=fixes&period=12m'];
    }

    #[DataProvider('pages')]
    public function testAPageOpensWithWhatWasKeptAsIfItsAddressSaidIt(string $list, string $url, string $chosen, string $address): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);

        $whole = $this->visit($url);
        self::assertSame(['chosen' => '', 'private' => null, 'opened' => false], $this->state($whole));
        self::assertSame(['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'list' => $list, 'seen' => ['newest' => '', 'rows' => 0]], json_decode((string) $whole->filter('[data-remembers]')->attr('data-remembers'), true));
        self::assertNull($whole->filter('[data-remembers]')->attr('checked'), 'Off until they switch it on');
        self::assertNull($whole->filter('[data-remembers]')->attr('name'), 'Never in the address');
        self::assertCount(1, $whole->filter('script[data-always-said] + .opens-later-shapes'));
        self::assertContains(strtok($url, '?'), explode(' ', (string) $whole->attr('data-remembered-page-places-value')));
        $this->assertLine(false, $whole);

        $opened = $this->visit($url, $list, $chosen);
        self::assertTrue($this->state($opened)['opened']);
        self::assertSame($address, $opened->attr('data-remembered-page-address-value'));
        $this->assertLine(true, $opened);

        // By a cookie, when the browser loads the page itself: a new visit, and pulled to refresh at the address without them
        foreach ([false, true] as $isAgain) {
            $loaded = $this->loadedByTheBrowser($this->client, $url, $list, $this->entry($chosen), $isAgain)->filter(self::PAGE);
            self::assertSame($this->state($opened), $this->state($loaded));
            self::assertSame($address, $loaded->attr('data-remembered-page-address-value'));
            $this->assertLine(true, $loaded);
        }

        // The same page from its own address: a link somebody sent has no line, but the board is the same one
        $linked = $this->visit($address);
        self::assertSame(['chosen' => $this->state($opened)['chosen'], 'private' => null, 'opened' => false], $this->state($linked));
        self::assertSame($this->board($opened), $this->board($linked));
        $this->assertLine(false, $linked);

        // The apps bring it up to date after a pause: the browser hands over what the address says already
        if (str_contains($address, '/country/') === false) {
            $this->assertLine(true, $this->visit($address, $list, $this->state($opened)['chosen']));
        }

        // Another filter in the address wins
        $name = $list === 'players' ? 'swaps' : ($list === 'records' ? 'unboxed' : 'favorites');

        if (str_contains($chosen, $name) === false) {
            self::assertSame($name . '=1', $this->state($this->visit($url . (str_contains($url, '?') ? '&' : '?') . $name . '=1', $list, $chosen))['chosen']);
        }
    }

    public function testTheAppsHaveTheLineToo(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->assertTheAppsHaveTheLine($this->client, array_column(iterator_to_array(self::pages()), 1));
    }

    public function testNobodyElseGetsThem(): void
    {
        foreach (self::pages() as [$list, $url, $chosen]) {
            $this->client->request('GET', $url, server: $this->kept($list, $chosen));
            $page = $this->client->getCrawler();
            self::assertCount(0, $page->filter(self::PAGE . ', [data-remembers], .opens-later-shapes, [data-testid="remembered-note"]'), 'A guest: ' . $list);
            self::assertCount(0, $page->filter('.filter-pill-x'), $list);
        }

        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);

        foreach (self::pages() as [$list, $url, $chosen]) {
            self::assertSame('', $this->state($this->visit($url, $list, $chosen))['chosen'], 'Kept for somebody else: ' . $list);
        }

        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (self::pages() as [$list, $url]) {
            self::assertSame('', $this->state($this->visit($url, $list, 'country[]=cz&period[]=month&scope[]=cz&limit=9999&pieces=1&type=groups'))['chosen'], 'Nothing it knows: ' . $list);
        }
    }

    public function testAPageInAnotherLanguageStaysInIt(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (
            [
            ['players', '/de/puzzler/alle', 'scope=cz&period=all_time', '/de/puzzler/alle?scope=cz&period=all_time'],
            ['records', '/de/rangliste/einzelspieler/500-teile', 'country=cz&first_try=1', '/de/rangliste/einzelspieler/500-teile/land/cz?first_try=1'],
            ['level', '/de/rangliste/level', 'country=cz', '/de/rangliste/level?country=cz'],
            ] as [$list, $url, $chosen, $address]
        ) {
            $opened = $this->visit($url, $list, $chosen);

            self::assertSame($address, $opened->attr('data-remembered-page-address-value'));
            $this->assertLine(true, $opened);
            self::assertSame('Mit deinen Filtern vom letzten Mal geöffnet.', trim($opened->filter('[data-testid="remembered-note"]')->text()));
            self::assertSame('de', $this->client->getCrawler()->filter('html')->attr('lang'));
            self::assertStringContainsString('Tschechien', $opened->text());
            self::assertSame([], $opened->filter('a[href^="/en/"], form[action^="/en/"]')->each(static fn (Crawler $link): string => $link->outerHtml()));
            self::assertSame($this->board($this->visit($address)), $this->board($opened));
        }
    }

    public function testAMembershipThatEndedDropsItsFiltersWithoutAWord(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);

        $opened = $this->visit('/en/ladder/solo/500-pieces', 'records', 'period=this-year&country=cz&unboxed=1', PlayerFixture::PLAYER_REGULAR);
        self::assertSame('period=this-year', $this->state($opened)['chosen'], 'The period is everybody\'s');
        $this->assertLine(true, $opened);
        self::assertCount(0, $opened->filter('[data-testid="records-locked-note"]'));

        $nothingLeft = $this->visit('/en/ladder/solo/500-pieces', 'records', 'country=cz', PlayerFixture::PLAYER_REGULAR);
        self::assertSame(['chosen' => '', 'private' => null, 'opened' => false], $this->state($nothingLeft));
        $this->assertLine(false, $nothingLeft);
        self::assertCount(0, $nothingLeft->filter('[data-testid="records-locked-note"]'));

        self::assertCount(1, $this->visit('/en/ladder/solo/500-pieces?country=cz')->filter('[data-testid="records-locked-note"]'), 'A link that asks for it says why');
    }

    public function testACountryInThePathIsAFilterOfTheAddress(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);

        $german = $this->visit('/en/ladder/solo/500-pieces/country/de', 'records', 'country=cz&first_try=1');
        self::assertSame(['chosen' => 'country=de', 'private' => null, 'opened' => false], $this->state($german));
        self::assertNotContains('/en/ladder/solo/500-pieces/country/de', explode(' ', (string) $german->attr('data-remembered-page-places-value')));
    }

    /**
     * An address that is one of the preset boards goes there, the kept filters with it
     */
    public function testRecordsOfAPresetBoardAreFoundUnderTheirOwnAddress(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->client->request('GET', '/en/records?type=pairs&pieces=500', server: $this->kept('records', 'first_try=1'));
        self::assertResponseRedirects('/en/ladder/pairs/500-pieces?first_try=1');

        // The board has a cookie of its own: with the filters in its address it would look like a link, and nothing were said of last time
        $this->loadedByTheBrowser($this->client, '/en/records?type=pairs&pieces=500', 'records', $this->entry('first_try=1'));
        self::assertResponseRedirects('/en/ladder/pairs/500-pieces');
    }

    public function testACountrysPlayersRememberNothing(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $this->client->request('GET', '/en/players-from-country/cz');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter(self::PAGE . ', [data-remembers]'));
    }

    public function testTheScriptKnowsTheSameFilters(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/remembered_lists.js');

        self::assertGreaterThan(0, preg_match_all("/^    '?([a-z-]+)'?: \\{\\n        names:/m", $script, $lists));
        self::assertSame(array_keys(RememberedLists::FILTERS), $lists[1]);

        foreach (RememberedLists::FILTERS as $list => $filters) {
            $line = "/^    '?" . preg_quote($list, '/') . "'?: \\{\\n        names: \\['" . implode("', '", $filters) . "'\\],\\n";
            self::assertMatchesRegularExpression($line . '/m', $script);
            self::assertSame(in_array($list, RememberedLists::ALWAYS_SAID, true) ? 1 : 0, preg_match($line . '        alwaysSaid: true,/m', $script), $list);
        }

        $cookie = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/remembered_cookie.js');
        self::assertStringContainsString("const PREFIX = '" . RememberedFiltersCookie::PREFIX . "';", $cookie);
        self::assertSame(1, preg_match('/const IN_NO_COOKIE = (\{.+\});/', $cookie, $private));
        self::assertSame(RememberedLists::IN_NO_COOKIE, json_decode((string) preg_replace(['/(\w+):/', "/'/"], ['"$1":', '"'], $private[1]), true));
    }

    private function visit(string $url, string $list = '', string $chosen = '', string $player = PlayerFixture::PLAYER_WITH_STRIPE): Crawler
    {
        $page = $this->client->request('GET', $url, server: $list === '' ? [] : $this->kept($list, $chosen, $player))->filter(self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page, $url);

        return $page;
    }

    /**
     * @return array<string, string>
     */
    private function kept(string $list, string $chosen, string $player = PlayerFixture::PLAYER_WITH_STRIPE): array
    {
        return self::header([['of' => $list, 'opens' => $this->entry($chosen, $player)]]);
    }

    /**
     * @return array{chosen: string, private: null, opened: bool}
     */
    private function state(Crawler $page): array
    {
        /** @var array{chosen: string, private: null, opened: bool} $state */
        $state = json_decode((string) $page->filter('[data-state]')->attr('data-state'), true, flags: JSON_THROW_ON_ERROR);

        return $state;
    }

    private function assertLine(bool $isThere, Crawler $page): void
    {
        self::assertSame($isThere ? null : '', $page->filter('.filter-place [data-remembered-page-target="note"]')->attr('hidden'));
        self::assertCount(1, $page->filter('[data-testid="remembered-note"]'));
    }

    /**
     * @return list<string>
     */
    private function board(Crawler $page): array
    {
        return $page->filter('.times-row, .players-directory-card')->each(static fn (Crawler $row): string => trim($row->text()));
    }
}
