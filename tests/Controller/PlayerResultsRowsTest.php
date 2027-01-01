<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Component\PlayerSolvedPuzzles;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LinksPuzzleArtists;
use SpeedPuzzling\Web\Tests\LiveComponentBrowserRequests;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\PlayerResultsAddress;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Show more" on a player's results brings only the next rows (PlayerResultsRowsController): page after page they are the very list
 * the page shows when Back asks for as many at once - same results, same rows, for the same viewer.
 */
final class PlayerResultsRowsTest extends WebTestCase
{
    use LinksPuzzleArtists;
    use LiveComponentBrowserRequests;

    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string PAGE = '/en/player-results/' . self::PLAYER;
    private const string ROWS = '/en/player-result-rows/' . self::PLAYER;
    private const int PAGE_SIZE = PlayerSolvedPuzzles::PAGE_SIZE;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->results(1, 170);
    }

    public function testPageAfterPageIsTheListAskedForAtOnce(): void
    {
        $this->assertPagesAreTheWholeList(['', '?sort=fastest', '?search=measured&sort=oldest', '?category=duo&sort=slowest']);

        // The owner has a menu in each row, a member levels and an order by them, any visitor their own time beside each
        TestingLogin::asPlayer($this->browser, self::PLAYER);
        $this->assertPagesAreTheWholeList(['', '?sort=best_rank', '?category=duo']);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->assertPagesAreTheWholeList(['?sort=hardest']);
    }

    public function testShowAllBringsTheRestOfAListThatFits(): void
    {
        $page = $this->browser->request('GET', self::PAGE);
        $total = $this->total($page);
        $all = $this->answer((string) $page->filter('[data-puzzle-load-more-target="all"]')->attr('data-next-url'));

        self::assertCount($total - self::PAGE_SIZE, $this->rowsIn($all['html']));
        self::assertSame([false, null, null], [$all['hasMore'], $all['nextUrl'], $all['allUrl']]);
        self::assertGreaterThanOrEqual($total, $all['grown']['limit']);

        $this->results(1000, 1350);
        self::assertCount(0, $this->browser->request('GET', self::PAGE)->filter('[data-puzzle-load-more-target="all"]'));
        self::assertCount(self::PAGE_SIZE, $this->rowsIn($this->answer(self::ROWS . '?offset=50&all=1')['html']), 'Typed by hand for a list that is too long');
    }

    /**
     * An address can be typed: what is only for members or the owner stays without effect, and nonsense brings no error
     */
    public function testTheAddressGivesNobodyMoreThanThePage(): void
    {
        $plain = $this->idsIn($this->answer(self::ROWS . '?offset=50')['html']);

        foreach (['sort=hardest', 'difficulty[]=0', 'first_try=1', 'from=2030-01-01', 'speed=900', 'collection=none', 'own[x]=none', 'sort[]=x&search[]=y', 'category=nonsense', 'brand=nonsense', 'limit=500'] as $query) {
            self::assertSame($plain, $this->idsIn($this->answer(self::ROWS . '?offset=50&' . $query)['html']), $query);
        }

        foreach (['-5', '99999999999999999999999', '1.5', ''] as $offset) {
            $this->answer(self::ROWS . '?offset=' . $offset);
        }

        $behind = $this->answer(self::ROWS . '?offset=5000');
        self::assertSame([], $this->rowsIn($behind['html']));
        self::assertFalse($behind['hasMore']);
    }

    /**
     * A filter the list gets one day must be in the next rows' address and be read from it, or those rows are of another list
     */
    public function testTheNextRowsKnowEveryFilterOfTheList(): void
    {
        self::linkArtists(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_CLARA]);
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_WITH_STRIPE);
        $whole = $this->list();
        $whole->openNextRows([]);
        $chosen = [
            'category' => 'solo', 'first_try' => '1', 'unboxed' => '1', 'relax' => '1', 'sort' => 'hardest', 'placing' => 'top3',
            'brand' => (string) array_key_first($whole->getAvailableManufacturers()), 'artist' => ArtistFixture::ARTIST_CLARA, 'pieces' => '400-900',
            'team' => $whole->getAvailableTeams()[0]['teamId'], 'search' => 'measured', 'from' => '2020-01-01', 'to' => '2030-01-01',
            'speed' => '20', 'than' => 'slower', 'unit' => 'min', 'difficulty' => ['2'],
        ];
        self::assertEqualsCanonicalizing(PlayerResultsAddress::PARAMETERS, array_keys($chosen), 'A new filter: add it here');

        $list = $this->list();
        $list->openNextRows($chosen);
        parse_str((string) parse_url($list->getNextRowsUrl(), PHP_URL_QUERY), $said);
        self::assertTrue($this->list()->openNextRows($said), 'The address means the same list');
        unset($said['list']);
        self::assertEquals($chosen + ['offset' => '0'], $said);
    }

    /**
     * The owner's collection and own fields are never in an address: the request says them as Back does. Signed out in another tab the
     * next rows would be of the whole list, so there are none, only the size for the page to draw its own list with
     */
    public function testAPrivateFilterGoesAlongAndTheRowsOfAnotherListAreRefused(): void
    {
        TestingLogin::asPlayer($this->browser, self::PLAYER);
        $page = $this->browser->request('GET', self::PAGE);
        $filtered = $this->browserLiveRequest($this->browser, $page->filter('[data-live-name-value="PlayerSolvedPuzzles"]'), updated: ['collection' => PlayerSolvedPuzzles::COLLECTION_NONE]);
        $kept = (string) $filtered->filter('[data-kept-rows]')->attr('data-kept-rows');
        $next = $this->nextUrl($filtered);
        self::assertStringNotContainsString('collection', $next);
        self::assertStringNotContainsString('none', $next);

        $rows = $this->answer($next, $kept);
        self::assertCount(self::PAGE_SIZE, $this->rowsIn($rows['html']));
        self::assertStringContainsString('"collection":"none"', $rows['keptRows']);
        self::assertSame(100, $rows['grown']['limit']);
        self::assertStringNotContainsString('none', (string) $rows['nextUrl']);
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $this->browser->getResponse()->headers->get('Cache-Control'));

        $this->assertRefused($next, null);
        $this->browser->restart();
        $this->assertRefused($next, $kept);
    }

    public function testAHiddenPrivateProfileHasNoRows(): void
    {
        $rows = '/en/player-result-rows/' . PlayerFixture::PLAYER_PRIVATE . '?offset=0';

        foreach ([null, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            $viewer === null ?: TestingLogin::asPlayer($this->browser, $viewer);
            $this->browser->request('GET', $rows);
            self::assertResponseStatusCodeSame(404);
        }

        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_PRIVATE] as $viewer) {
            TestingLogin::asPlayer($this->browser, $viewer);
            self::assertNotSame([], $this->rowsIn($this->answer($rows)['html']));
        }
    }

    private function assertRefused(string $address, null|string $kept): void
    {
        $this->browser->request('GET', $address, server: self::asKept($kept));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('{"grown":{"limit":100}}', $this->browser->getResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * @param list<string> $lists
     */
    private function assertPagesAreTheWholeList(array $lists): void
    {
        foreach ($lists as $list) {
            $page = $this->browser->request('GET', self::PAGE . $list);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $page->filter('[data-kept-rows]'), 'Nothing was opened yet');
            $second = $this->answer($this->nextUrl($page));
            $third = $this->answer((string) $second['nextUrl']);
            self::assertSame([100, 150], [$second['grown']['limit'], $third['grown']['limit']]);
            $rows = [...$this->rowsOf($page), ...$this->rowsIn($second['html']), ...$this->rowsIn($third['html'])];

            $back = $this->browser->request('GET', self::PAGE . $list, server: self::asKept($third['keptRows']));
            self::assertCount(150, $rows, $list);
            self::assertSame($rows, $this->rowsOf($back), $list);
            self::assertSame([$third['keptRows']], $back->filter('[data-kept-rows]')->extract(['data-kept-rows']), $list);
            self::assertSame($third['countLabel'], $back->filter('[data-show-more-count]')->text(), $list);
            self::assertSame($third['buttonLabel'], $back->filter('[data-show-more-label]')->text(), $list);
            self::assertSame($third['nextUrl'], $this->nextUrl($back), $list);
        }
    }

    private function list(): PlayerSolvedPuzzles
    {
        $list = self::getContainer()->get(PlayerSolvedPuzzles::class);
        $list->playerId = self::PLAYER;

        return $list;
    }

    private function nextUrl(Crawler $page): string
    {
        return (string) $page->filter('[data-puzzle-load-more-target="button"]')->attr('data-next-url');
    }

    private function total(Crawler $page): int
    {
        self::assertSame(1, preg_match('/(\d+)$/', $page->filter('[data-show-more-count]')->text(), $found));

        return (int) $found[1];
    }

    /**
     * As kept_rows.js says them
     *
     * @return array<string, string>
     */
    private static function asKept(null|string $kept): array
    {
        return $kept === null ? [] : ['HTTP_' . str_replace('-', '_', strtoupper(RequestedKeptRows::HEADER)) => rawurlencode('[' . $kept . ']')];
    }

    /**
     * @return array{html: string, hasMore: bool, nextUrl: null|string, allUrl: null|string, buttonLabel: string, countLabel: string, keptRows: string, grown: array{limit: int}}
     */
    private function answer(string $address, null|string $kept = null): array
    {
        $this->browser->request('GET', $address, server: self::asKept($kept));
        self::assertResponseIsSuccessful($address);

        /** @var array{html: string, hasMore: bool, nextUrl: null|string, allUrl: null|string, buttonLabel: string, countLabel: string, keptRows: string, grown: array{limit: int}} $answer */
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $answer;
    }

    /**
     * @return list<string>
     */
    private function rowsIn(string $html): array
    {
        return $this->rowsOf(self::table($html));
    }

    /**
     * @return list<string>
     */
    private function rowsOf(Crawler $page): array
    {
        return $page->filter('tbody > tr[id^="solved-"]')->each(static fn (Crawler $row): string => $row->outerHtml());
    }

    /**
     * @return list<string>
     */
    private function idsIn(string $html): array
    {
        return self::table($html)->filter('tbody > tr')->each(static fn (Crawler $row): string => (string) $row->attr('id'));
    }

    private static function table(string $html): Crawler
    {
        return new Crawler('<table><tbody>' . $html . '</tbody></table>');
    }

    /**
     * Copies of a puzzle, each solved once alone and once in a pair, every one with a time and a day of its own
     */
    private function results(int $from, int $to): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "CREATE TEMP TABLE measured_puzzle ON COMMIT DROP AS SELECT puzzle.*, g AS copy FROM puzzle, generate_series({$from}, {$to}) g WHERE puzzle.id = :puzzle",
            ['puzzle' => PuzzleFixture::PUZZLE_500_02],
        );
        $database->executeStatement("UPDATE measured_puzzle SET id = gen_uuid_v7(), name = 'Measured ' || copy, search_names = 'measured ' || copy");
        $database->executeStatement(
            "CREATE TEMP TABLE measured_time ON COMMIT DROP AS
             SELECT pst.*, measured_puzzle.id AS copy_puzzle_id, copy FROM puzzle_solving_time pst, measured_puzzle
             WHERE pst.id IN (
                SELECT DISTINCT ON (puzzling_type) id FROM puzzle_solving_time
                WHERE player_id = :player AND puzzling_type IN ('solo', 'duo') AND seconds_to_solve IS NOT NULL AND suspicious = false ORDER BY puzzling_type, id
             )",
            ['player' => self::PLAYER],
        );
        $database->executeStatement(
            "UPDATE measured_time SET id = gen_uuid_v7(), puzzle_id = copy_puzzle_id, seconds_to_solve = seconds_to_solve + copy,
                finished_at = finished_at - copy * INTERVAL '1 hour', tracked_at = tracked_at - copy * INTERVAL '1 hour'",
        );
        $database->executeStatement('ALTER TABLE measured_puzzle DROP COLUMN copy');
        $database->executeStatement('ALTER TABLE measured_time DROP COLUMN copy_puzzle_id, DROP COLUMN copy');
        $database->executeStatement('INSERT INTO puzzle SELECT * FROM measured_puzzle');
        $database->executeStatement('INSERT INTO puzzle_solving_time SELECT * FROM measured_time');
        $database->executeStatement('DROP TABLE measured_puzzle');
        $database->executeStatement('DROP TABLE measured_time');
    }
}
