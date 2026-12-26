<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Message\ReorderCollections;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CollectionOrder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The library page and everything that lists a player's collections shows them in the player's own order
 * (docs/features/collections/types-and-look.md "Library page"). The rule itself: ReorderCollectionsHandlerTest.
 */
final class CollectionOrderOnPagesTest extends WebTestCase
{
    use QueryCountAssertions;

    // A member with two public collections: Trefl is the newer one
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string TREFL = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string RAVENSBURGER = CollectionFixture::COLLECTION_PUBLIC;
    private const string LIBRARY = '/en/puzzle-library/' . self::OWNER;
    private const string SAVE = '/en/collections-order';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testTheLibraryShowsTheOrderToTheOwnerAndToVisitors(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);
        self::assertSame([CollectionOrder::MAIN, self::TREFL, self::RAVENSBURGER], self::rows($this->browser->request('GET', self::LIBRARY)));

        $this->save([self::RAVENSBURGER, CollectionOrder::MAIN, self::TREFL]);
        self::assertResponseStatusCodeSame(204);

        $page = $this->browser->request('GET', self::LIBRARY);
        self::assertSame([self::RAVENSBURGER, CollectionOrder::MAIN, self::TREFL], self::rows($page));
        // The first one goes no higher, the last one no lower
        self::assertSame([self::RAVENSBURGER], $page->filter('[data-collection]:has([data-move="up"][disabled])')->extract(['data-collection']));
        self::assertSame([self::TREFL], $page->filter('[data-collection]:has([data-move="down"][disabled])')->extract(['data-collection']));

        // A visitor: the same order, the main collection missing when it is private, nothing to move
        $this->connection()->update('player', ['puzzle_collection_visibility' => 'private'], ['id' => self::OWNER]);
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $page = $this->browser->request('GET', self::LIBRARY);
        self::assertSame([self::RAVENSBURGER, self::TREFL], self::rows($page));
        self::assertCount(0, $page->filter('[data-controller~="library-order"], [data-library-handle], [data-move], .library-menu, [data-testid="library-create"]'));
    }

    /**
     * Each picker, whatever it is built of: the ids in its options are in the player's order. The default collection
     * (listed first in the "add" pickers) is the browser's work: CollectionPickerDefaultScriptTest.
     */
    public function testEveryPickerListsThemInThatOrder(): void
    {
        $this->order([self::RAVENSBURGER, CollectionOrder::MAIN, self::TREFL]);
        $puzzle = $this->puzzleInNoCollection();
        $item = $this->orderedPuzzle($puzzle);
        $ordered = $this->collectionOf($item);
        $system = Collection::SYSTEM_ID;
        TestingLogin::asPlayer($this->browser, self::OWNER);

        $expected = [self::RAVENSBURGER, $system, $ordered, self::TREFL];
        $pickers = [
            'Add a puzzle' => ['/en/puzzle-add?mode=collection', $expected],
            'Add to collection' => ['/en/collections/' . $puzzle . '/add', [self::RAVENSBURGER, $system, self::TREFL]],
            'Move' => ['/en/collections/' . $puzzle . '/move?sourceCollectionId=' . $ordered, [self::RAVENSBURGER, $system, self::TREFL]],
            'It arrived' => ['/en/collections/item/' . $item . '/arrived', [self::RAVENSBURGER, $system, self::TREFL]],
            'What next?' => ['/en/what-to-solve-next', $expected],
            'My data' => ['/en/my-data?tab=puzzles', [self::RAVENSBURGER, 'main', $ordered, self::TREFL]],
            'Scanning' => ['/en/multiscan', $expected],
            // The owner's results: only the collections holding a solved puzzle (the list of ordered ones holds none)
            'Results' => ['/en/player-results/' . self::OWNER, [self::RAVENSBURGER, 'main', self::TREFL]],
        ];

        foreach ($pickers as $name => [$url, $order]) {
            $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful($name);
            self::assertSame($order, self::options((string) $this->browser->getResponse()->getContent(), $order), $name);
        }
    }

    public function testOnlyASignedInPlayerOfTheSiteSavesAnOrder(): void
    {
        $this->browser->request('POST', self::SAVE, content: '{"order": ["main"]}');
        self::assertResponseRedirects();

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('GET', self::LIBRARY);
        $this->browser->request('POST', self::SAVE, server: ['HTTP_X_CSRF_TOKEN' => 'made-up'], content: '{"order": ["main"]}');
        self::assertResponseStatusCodeSame(403);

        foreach (['', 'nonsense', '{}', '{"order": []}', '{"order": "main"}', '["main"]', '1'] as $content) {
            $this->save($content);
            self::assertResponseStatusCodeSame(400, $content);
        }

        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM collection WHERE position IS NOT NULL'));
    }

    /**
     * Reordering is free: a lapsed member keeps their collections and arranges them. What needs a membership is locked.
     */
    public function testAPlayerWithoutAMembershipReorders(): void
    {
        $owner = PlayerFixture::PLAYER_REGULAR;
        $this->connection()->executeStatement('DELETE FROM membership WHERE player_id = :owner', ['owner' => $owner]);
        TestingLogin::asPlayer($this->browser, $owner);
        $page = $this->browser->request('GET', '/en/puzzle-library/' . $owner);

        self::assertSame([CollectionOrder::MAIN, CollectionFixture::COLLECTION_FAVORITES, CollectionFixture::COLLECTION_PRIVATE], self::rows($page));
        self::assertCount(3, $page->filter('[data-library-handle]'));
        self::assertCount(2, $page->filter('[data-testid="library-list-locked"][data-bs-target="#membersExclusiveModal"]'), 'Lend & borrow, Sell & swap');
        self::assertSame('#membersExclusiveModal', $page->filter('[data-testid="library-create"]')->attr('data-bs-target'));
        self::assertSame('Create collection (Members only)', $page->filter('[data-testid="library-create"]')->text(), 'The lock in words, for a screen reader');
        self::assertCount(0, $page->filter('[data-testid="default-collection-badge"]'));

        $this->save([CollectionFixture::COLLECTION_PRIVATE, CollectionFixture::COLLECTION_FAVORITES, CollectionOrder::MAIN], '/en/puzzle-library/' . $owner);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(
            [CollectionFixture::COLLECTION_PRIVATE, CollectionFixture::COLLECTION_FAVORITES, CollectionOrder::MAIN],
            self::rows($this->browser->request('GET', '/en/puzzle-library/' . $owner)),
        );
    }

    public function testAPlayerWithTheMainCollectionOnlyHasNothingToReorder(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $page = $this->browser->request('GET', '/en/puzzle-library/' . PlayerFixture::PLAYER_WITH_FAVORITES);

        self::assertSame([CollectionOrder::MAIN], self::rows($page));
        self::assertCount(0, $page->filter('[data-controller~="library-order"], [data-library-handle], [data-move], [data-testid="library-reorder"]'));
        self::assertCount(1, $page->filter('[data-testid="library-create"]'));
    }

    /**
     * The five lists keep everything their cards had: the page, its settings, the sales history
     */
    public function testTheFiveListsStandAboveTheCollections(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $page = $this->browser->request('GET', self::LIBRARY);

        self::assertSame(
            ['library-list-lend-borrow', 'library-list-sell-swap', 'library-list-wish-list', 'library-list-solved', 'library-list-unsolved'],
            $page->filter('[data-testid="library-lists"] > li')->extract(['data-testid']),
        );

        foreach ($page->filter('[data-testid="library-lists"] > li')->each(static fn (Crawler $tile): array => [$tile->filter('a.stretched-link')->count(), $tile->filter('.dropdown-item[data-turbo-frame="modal-frame"]')->count()]) as $links) {
            self::assertSame([1, 1], $links);
        }

        self::assertCount(1, $page->filter('[data-testid="library-list-sell-swap"] a[href$="/en/sold-swapped-history/' . self::OWNER . '"]'));
    }

    public function testTheNumberOfStatementsDoesNotGrowWithTheCollections(): void
    {
        $owner = PlayerFixture::PLAYER_WITH_FAVORITES;
        TestingLogin::asPlayer($this->browser, $owner);
        $this->browser->request('GET', '/en/puzzle-library/' . $owner);

        $this->collections($owner, 1);
        $one = $this->statementsOf('/en/puzzle-library/' . $owner);
        $this->collections($owner, 59);
        $sixty = $this->statementsOf('/en/puzzle-library/' . $owner);

        self::assertCount(61, self::rows($this->browser->getCrawler()));
        self::assertSame($one, $sixty);
        self::assertLessThanOrEqual(17, $sixty);

        // Shared ones cost one more, for all of them: how many people each is shared with
        $this->connection()->update('collection', ['visibility' => 'shared'], ['player_id' => $owner]);
        self::assertSame($sixty + 1, $this->statementsOf('/en/puzzle-library/' . $owner));
    }

    private function statementsOf(string $url): int
    {
        $this->startCountingQueries($this->browser);
        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $this->queryCount($this->browser);
    }

    private function collections(string $owner, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->connection()->insert('collection', [
                'id' => Uuid::uuid7()->toString(),
                'player_id' => $owner,
                'name' => 'Collection ' . $i,
                'visibility' => 'private',
                'type' => 'owned',
                'created_at' => '2026-01-01',
            ]);
        }
    }

    private function puzzleInNoCollection(): string
    {
        $id = PuzzleFixture::PUZZLE_9000;
        $this->connection()->executeStatement('DELETE FROM collection_item WHERE player_id = :owner AND puzzle_id = :puzzle', ['owner' => self::OWNER, 'puzzle' => $id]);

        return $id;
    }

    /** A list of ordered puzzles made after the order was saved: right under the main collection */
    private function orderedPuzzle(string $puzzle): string
    {
        $list = Uuid::uuid7()->toString();
        $item = Uuid::uuid7()->toString();
        $this->connection()->insert('collection', ['id' => $list, 'player_id' => self::OWNER, 'name' => 'On its way', 'visibility' => 'private', 'type' => 'ordered', 'created_at' => '2026-01-01']);
        $this->connection()->insert('collection_item', ['id' => $item, 'collection_id' => $list, 'player_id' => self::OWNER, 'puzzle_id' => $puzzle, 'added_at' => '2026-01-01']);

        return $item;
    }

    private function collectionOf(string $item): string
    {
        $id = $this->connection()->fetchOne('SELECT collection_id FROM collection_item WHERE id = :item', ['item' => $item]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * @param list<string> $order
     */
    private function order(array $order): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReorderCollections(self::OWNER, $order));
    }

    /**
     * As library_order_controller.js does it
     *
     * @param list<string>|string $order a string = the body as it is
     */
    private function save(array|string $order, string $library = self::LIBRARY): void
    {
        $token = $this->browser->request('GET', $library)->filter('[data-controller~="library-order"]')->attr('data-library-order-token-value');
        $content = is_string($order) ? $order : json_encode(['order' => $order], JSON_THROW_ON_ERROR);

        $this->browser->request('POST', self::SAVE, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => (string) $token], content: $content);
    }

    /**
     * @return list<string>
     */
    private static function rows(Crawler $page): array
    {
        return array_values(array_filter($page->filter('[data-testid="library-collections"] > li')->extract(['data-collection']), is_string(...)));
    }

    /**
     * The ids in the order the page's options have them: <option value>, a checkbox's value or Tom Select's JSON
     *
     * @param list<string> $ids
     * @return list<string>
     */
    private static function options(string $html, array $ids): array
    {
        preg_match_all(
            '/(?:<option value="|type="(?:checkbox|radio)"[^>]*? value="|"value":")(' . implode('|', array_map(preg_quote(...), $ids)) . ')"/',
            html_entity_decode($html),
            $found,
        );

        return array_values(array_unique($found[1]));
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
