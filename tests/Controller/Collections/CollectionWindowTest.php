<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Services\CollectionWindow;
use SpeedPuzzling\Web\Tests\CollectionListAnswers;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Who gets the page of a big collection with its first rows alone (Services\CollectionWindow), and what that page still says of
 * the whole list. The script that brings the rest: FarRowsScriptTest.
 */
final class CollectionWindowTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string OWNER = PlayerFixture::PLAYER_ADMIN;
    private const string PAGE = '/en/puzzle-collection/' . self::OWNER;

    /** An ordinary player, and a collection they made */
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PLAYERS_PAGE = '/en/puzzle-collection/' . self::PLAYER;
    private const string PLAYERS_COLLECTION = '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    /**
     * @param non-empty-string $address
     */
    #[TestWith([null, self::OWNER, self::PAGE], 'an admin, everything they own')]
    #[TestWith(['everybody', self::PLAYER, self::PLAYERS_COLLECTION], 'a player, a collection they made')]
    public function testABigCollectionOfItsOwnerComesWithItsFirstRows(null|string $audience, string $owner, string $address): void
    {
        // null = as the site is set up: admins
        if ($audience !== null) {
            $this->overrideFeatureFlagEnvValue('COLLECTION_WINDOW', $audience);
        }

        $this->fill(CollectionWindow::FROM, $owner);
        TestingLogin::asPlayer($this->browser, $owner);
        $page = $this->browser->request('GET', $address);

        self::assertResponseIsSuccessful();
        self::assertCount(50, self::rowsOf($page));
        self::assertSame('300 puzzles', $page->filter('#collection-count')->text());
        self::assertStringContainsString('300', $page->filter('[data-collection-filter-target="visibleCount"]')->text());

        // Its script asks for the rest here, and both addresses answer
        $list = $page->filter('[data-controller~="collection-filter"]');
        self::assertSame(CollectionListAnswers::address($address) . '/data.json', $list->attr('data-collection-filter-data-url-value'));
        self::assertSame(CollectionListAnswers::address($address) . '/rows?display=off', $list->attr('data-collection-filter-rows-url-value'));

        // A filter whose use hangs on the whole list is there
        foreach (['pieces', 'brand', 'artist'] as $filter) {
            self::assertCount(1, $page->filter('.filter-sheet [data-filter-part="' . $filter . '"]:not([hidden])'), $filter);
        }

        // Without the script: a plain link, and nothing is out of sight
        $more = $page->filter('[data-collection-filter-target="end"]:not([hidden]) a[data-show-more-target="button"]');
        self::assertSame($address . '?part=2', $more->attr('href'));
        self::assertCount(0, $page->filter('.rows-in-steps'));
        self::assertSame('This page is out of date. Load it again', $page->filter('[data-collection-filter-target="outOfDate"]')->text());
        self::assertSame($address, $page->filter('[data-collection-filter-target="outOfDate"] a')->attr('href'));
        self::assertCount(2, $page->filter('[data-collection-filter-target="waits"][hidden], [data-collection-filter-target="outOfDate"][hidden]'));
        self::assertSame(['index, follow'], $page->filter('meta[name="robots"]')->extract(['content']));

        // The browser cannot print it: a page of its own can, on the web alone
        $print = $page->filter('form[data-action="submit->collection-filter#listToPrint"][target="_blank"][data-turbo="false"]');
        self::assertMatchesRegularExpression('~^/en/collection/(__system_collection__|' . CollectionFixture::COLLECTION_PUBLIC . ')/print$~', (string) $print->attr('action'));
        self::assertSame(['Print the list', ''], [$print->filter('button')->text(), (string) $print->filter('input[name="puzzles"]')->attr('value')]);
        self::assertStringStartsWith('Only some of the puzzles are printed here.', $page->filter('.d-print-block')->text());
        $inTheApp = $this->browser->request('GET', $address, server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling Android; Hotwire Native Android; Turbo Native Android; bridge-components: []; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)']);
        self::assertCount(50, self::rowsOf($inTheApp));
        self::assertCount(0, $inTheApp->filter('[data-testid="collection-print-link"], .d-print-block'));

        // A remembered order: these rows are not seen before the script knows the right ones
        self::assertCount(1, $page->filter('#collection-list-container > .opens-later-shapes[data-order] + script'));

        $first = self::rowsOf($page);
        $second = $this->browser->click($more->link());
        self::assertCount(50, self::rowsOf($second));
        self::assertSame([], array_intersect($first, self::rowsOf($second)));
        // Nothing that means the whole list, and no page of its own for a search engine
        self::assertCount(0, $second->filter('.filter-place, [data-collection-selection-target], [data-collection-filter-data-url-value]'));
        self::assertSame(['noindex, follow'], $second->filter('meta[name="robots"]')->extract(['content']));
        self::assertStringEndsWith($address, (string) $second->filter('link[rel="canonical"]')->attr('href'));
        self::assertSame([$address, $address . '?part=3'], $second->filter('.page-numbers-arrow')->extract(['href']));

        // More than there are: the last part
        $last = $this->browser->request('GET', $address . '?part=99');
        self::assertSame([$address . '?part=5'], $last->filter('.page-numbers-arrow')->extract(['href']));
        self::assertCount(50, self::rowsOf($last));
    }

    /**
     * @param non-empty-string $address
     */
    #[TestWith([null, 300, self::PLAYER, self::PLAYERS_PAGE, self::PLAYER], 'a player who is no admin')]
    #[TestWith([null, 300, self::PLAYER, self::PLAYERS_COLLECTION, self::PLAYER], 'a player who is no admin, a collection they made')]
    #[TestWith([null, 300, self::PLAYER, self::PLAYERS_PAGE, self::OWNER], 'an admin at somebody else')]
    #[TestWith([null, 299, self::OWNER, self::PAGE, self::OWNER], 'one puzzle too few')]
    #[TestWith(['nobody', 300, self::OWNER, self::PAGE, self::OWNER], 'switched off')]
    #[TestWith(['a word nobody knows', 300, self::OWNER, self::PAGE, self::OWNER], 'a mistake in the setting')]
    #[TestWith(['everybody', 300, self::OWNER, self::PAGE, PlayerFixture::PLAYER_REGULAR], 'somebody else')]
    #[TestWith(['everybody', 300, self::OWNER, self::PAGE, null], 'a guest')]
    public function testEverybodyElseHasEveryRowInThePage(null|string $audience, int $puzzles, string $owner, string $address, null|string $viewer): void
    {
        if ($audience !== null) {
            $this->overrideFeatureFlagEnvValue('COLLECTION_WINDOW', $audience);
        }

        $this->fill($puzzles, $owner);

        if ($viewer !== null) {
            TestingLogin::asPlayer($this->browser, $viewer);
        }

        // An address with a part is the whole page to them, and still no page of its own for a search engine
        $page = $this->browser->request('GET', $address . '?part=2');

        self::assertResponseIsSuccessful();
        self::assertCount($puzzles, self::rowsOf($page));
        self::assertCount(0, $page->filter('[data-collection-filter-data-url-value], [data-collection-filter-target="waits"]'));
        self::assertCount(0, $page->filter('#collection-list-container > .opens-later-shapes[data-order]'));
        self::assertCount(1, $page->filter('.rows-in-steps'));
        self::assertCount(0, $page->filter('[data-testid="collection-print-link"], .d-print-block'), 'The browser prints it whole.');
        self::assertCount(1, $page->filter('[data-collection-filter-target="end"][hidden] button[data-action="collection-filter#showMore"]'));
        self::assertSame(['noindex, follow'], $page->filter('meta[name="robots"]')->extract(['content']));
        self::assertStringEndsWith($address, (string) $page->filter('link[rel="canonical"]')->attr('href'));
    }

    /**
     * "Display" was changed in another window: rows that come later are drawn like those that are there
     */
    public function testLaterRowsFollowTheDisplayOfThePage(): void
    {
        $this->fill(3);
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $id = self::rowsOf($this->browser->request('GET', self::PAGE))[0];
        $asked = CollectionListAnswers::address(self::PAGE) . '/rows?ids=' . $id;
        // Only "My times" writes this on a row
        $showsTimes = fn (string $display): bool => str_contains((string) $this->browser->request('GET', $asked . $display)->outerHtml(), 'data-my-fastest-seconds');

        self::assertFalse($showsTimes(''));
        self::assertTrue($showsTimes('&display=times'));
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE player SET collection_display_mode = 'times' WHERE id = :id", ['id' => self::OWNER]);
        self::assertTrue($showsTimes(''));
        self::assertFalse($showsTimes('&display=off'));
        self::assertTrue($showsTimes('&display=nonsense'), 'A word nobody knows: as the person sees rows now.');
    }

    /**
     * @return list<string>
     */
    private static function rowsOf(Crawler $page): array
    {
        return $page->filter('#collection-list-container [data-puzzle-id][data-collection-filter-target="item"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-puzzle-id'));
    }

    /**
     * The same puzzles in the player's main collection and, for the player who has one, in the collection they made
     */
    private function fill(int $puzzles, string $owner = self::OWNER): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'public' WHERE id = :id", ['id' => $owner]);
        $database->executeStatement('DELETE FROM collection_item WHERE player_id = :id', ['id' => $owner]);
        $database->executeStatement(
            "WITH copies AS (INSERT INTO puzzle SELECT (json_populate_record(p, json_build_object('id', gen_uuid_v7(), 'ean', null, 'identification_number', null))).* FROM puzzle p, generate_series(1, :count) WHERE p.id = :source RETURNING id),
             lists AS (SELECT CAST(NULL AS uuid) AS id UNION ALL SELECT id FROM collection WHERE id = :made AND player_id = :owner)
             INSERT INTO collection_item (id, player_id, collection_id, puzzle_id, added_at, copies) SELECT gen_uuid_v7(), :owner, lists.id, copies.id, " . TestClock::SQL_NOW . ', 1 FROM copies, lists',
            ['owner' => $owner, 'source' => PuzzleFixture::PUZZLE_500_01, 'count' => $puzzles, 'made' => CollectionFixture::COLLECTION_PUBLIC],
        );
    }
}
