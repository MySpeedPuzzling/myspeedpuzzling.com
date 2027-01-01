<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\RowMenus;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\FoldAssertions;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The owner's page of a collection by its type (docs/features/collections/types-and-look.md): what it offers, what it
 * refuses when asked anyway, and the answers of "Mark as done", "Put back on the list", "It arrived" and the sold dialog.
 * Who else sees what is DoneItemsPrivacyCanaryTest's.
 *
 * COLLECTION_STRIPE_TREFL of PLAYER_WITH_STRIPE (a member): ITEM_17 = PUZZLE_1000_04, ITEM_18 = PUZZLE_500_02 (listed as
 * SELLSWAP_02, also in her main collection), ITEM_30 = PUZZLE_1000_05.
 */
final class CollectionOfATypeTest extends WebTestCase
{
    use FoldAssertions;

    use QueryCountAssertions;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LIST = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string PAGE = '/en/collection/' . self::LIST;
    private const string DONE = '/en/collections/item/' . CollectionItemFixture::ITEM_17 . '/done';
    private const string OPEN_AGAIN = '/en/collections/item/' . CollectionItemFixture::ITEM_17 . '/open-again';
    private const string ARRIVED = '/en/collections/item/' . CollectionItemFixture::ITEM_17 . '/arrived';

    /**
     * @return iterable<string, array{string, bool, bool, bool}>
     */
    public static function types(): iterable
    {
        // type, tools of own puzzles, "Mark as done", "It arrived"
        yield 'My puzzles' => ['owned', true, false, false];
        yield 'Wishlist' => ['wishlist', false, false, false];
        yield 'Ordered' => ['ordered', false, false, true];
        yield 'To do' => ['to_do', false, true, false];
        yield 'Practice' => ['practice', false, false, false];
        yield 'Sold' => ['sold', false, false, false];
        yield 'Just a list' => ['list', false, false, false];
    }

    #[DataProvider('types')]
    public function testThePageOffersWhatTheTypeAllowsAndTheServerSaysTheSame(string $type, bool $ownPuzzles, bool $marksDone, bool $arrives): void
    {
        $browser = $this->owner($type);
        $this->database()->update('collection_item', ['copies' => 3], ['id' => CollectionItemFixture::ITEM_17]);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $crawler = RowMenus::opened($crawler);

        $card = $crawler->filter('#library-collection-' . PuzzleFixture::PUZZLE_1000_04);
        self::assertCount($marksDone ? 1 : 0, $card->filter('[data-testid="collection-item-done"]'));
        self::assertCount($arrives ? 1 : 0, $card->filter('[data-testid="collection-item-arrived"]'));
        self::assertCount($ownPuzzles ? 1 : 0, $card->filter('[data-testid="collection-item-copies"]'));

        $links = implode("\n", $crawler->filter('a[href], button[formaction]')->each(static fn (Crawler $link): string => $link->attr('href') . ' ' . $link->attr('formaction')));
        $tools = [
            '/collections/' . self::LIST . '/selected/lend' => 'lend the selected',
            '/collection/' . self::LIST . '/labels' => 'labels',
            '/en/lend/' . PuzzleFixture::PUZZLE_1000_05 => 'lend one',
            '/en/sell-swap/' . PuzzleFixture::PUZZLE_1000_05 . '/add' => 'sell one',
        ];

        foreach ($tools as $address => $tool) {
            $ownPuzzles
                ? self::assertStringContainsString($address, $links, 'No canary: ' . $tool)
                : self::assertStringNotContainsString($address, $links, $tool);
        }

        // The sheet of one item: no copies, no photos of a copy
        $sheet = $browser->request('GET', $crawler->filter('[data-testid="your-copy-link"]')->first()->attr('href') ?? '', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        self::assertCount($ownPuzzles ? 1 : 0, $sheet->filter('[data-testid="your-copy-copies"]'));
        self::assertSame($ownPuzzles ? 'Your copy' : 'Details', trim($sheet->filter('.modal-title')->text()));

        // Asked anyway
        $from = '?context=collection-detail&collection_id=' . self::LIST;
        foreach (
            [
            '/en/lend/' . PuzzleFixture::PUZZLE_1000_05 . $from => 422,
            '/en/sell-swap/' . PuzzleFixture::PUZZLE_1000_05 . '/add' . $from => 422,
            '/en/collection/' . self::LIST . '/labels' => 404,
            self::ARRIVED => $arrives ? 200 : 422,
            ] as $url => $refusal
        ) {
            $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
            self::assertResponseStatusCodeSame($ownPuzzles && $url !== self::ARRIVED ? 200 : $refusal, $url);
        }
    }

    public function testMarkedAsDoneItMovesToTheSectionAndBack(): void
    {
        $browser = $this->owner('to_do');
        $this->post($browser, self::DONE, $this->tokenOf(RowMenus::opened($browser->request('GET', self::PAGE)), self::DONE), stream: true);

        self::assertResponseIsSuccessful();
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('action="remove" target="library-collection-' . PuzzleFixture::PUZZLE_1000_04 . '"', $stream);
        self::assertStringContainsString('action="replace" target="collection-done-section"', $stream);
        self::assertStringContainsString('1 of 3 done', $stream);

        // The section of the page it would be on
        $page = $browser->request('GET', self::PAGE);
        self::assertCount(1, $page->filter('#collection-done-section'));
        self::assertFolds([''], $page->filter('[data-testid="collection-done"] > details'));
        self::assertSame('1 of 3 done', $page->filter('[data-testid="collection-done"] .fold-note')->text());
        $this->post($browser, self::OPEN_AGAIN, $this->tokenOf($page, self::OPEN_AGAIN));
        self::assertResponseRedirects(self::PAGE);
        self::assertCount(1, $browser->followRedirect()->filter('#library-collection-' . PuzzleFixture::PUZZLE_1000_04));

        // Without the stream, and without the token
        $this->post($browser, self::DONE, 'csrf-token');
        self::assertResponseRedirects(self::PAGE);
        $this->post($browser, self::OPEN_AGAIN, '');
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->isDone(CollectionItemFixture::ITEM_17));

        // Somebody else's
        $browser->restart();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->post($browser, self::OPEN_AGAIN, 'csrf-token');
        self::assertResponseStatusCodeSame(404);
        self::assertTrue($this->isDone(CollectionItemFixture::ITEM_17));
    }

    public function testRemovingChangesTheProgress(): void
    {
        $browser = $this->owner('to_do');
        $this->database()->update('collection_item', ['done_at' => TestClock::sqlParameter()], ['collection_id' => self::LIST, 'puzzle_id' => PuzzleFixture::PUZZLE_1000_04]);

        // An open one off the list
        $browser->request('POST', '/en/collections/' . PuzzleFixture::PUZZLE_1000_05 . '/remove', ['collectionId' => self::LIST, 'currentCollectionId' => self::LIST, 'context' => 'collection-detail'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertStringContainsString('1 of 2 done', (string) $browser->getResponse()->getContent());

        // The finished one for good
        $browser->request('POST', '/en/collections/' . PuzzleFixture::PUZZLE_1000_04 . '/remove', ['collectionId' => self::LIST, 'currentCollectionId' => self::LIST, 'context' => 'done-section'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('target="collection-done-section"', $stream);
        self::assertStringNotContainsString('data-testid="collection-done"', $stream);
        self::assertStringNotContainsString('target="collection-count"', $stream);
    }

    public function testSolvedInBulkTheyAreDoneWhenThePageComesBack(): void
    {
        $browser = $this->owner('to_do');
        $url = '/en/collections/' . self::LIST . '/selected/mark-solved';
        $selected = ['puzzleIds' => [PuzzleFixture::PUZZLE_1000_04, PuzzleFixture::PUZZLE_1000_05]];
        $crawler = $browser->request('POST', $url, [...$selected, '_token' => 'csrf-token'], server: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();

        $browser->request('POST', $url, $crawler->filter('form')->form()->getPhpValues(), server: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->isDone(CollectionItemFixture::ITEM_17));
        self::assertTrue($this->isDone(CollectionItemFixture::ITEM_30));
    }

    public function testItArrivesInTheDefaultCollectionUnlessAnotherIsPicked(): void
    {
        $browser = $this->owner('ordered');
        $this->database()->update('player', ['default_collection_id' => CollectionFixture::COLLECTION_PUBLIC], ['id' => self::OWNER]);
        $crawler = $browser->request('GET', self::ARRIVED, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('[data-testid="arrived-form"]')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['collection_puzzle_action_form'] ?? null);
        self::assertSame(CollectionFixture::COLLECTION_PUBLIC, $values['collection_puzzle_action_form']['collection'] ?? null);

        // A list is neither offered nor taken
        self::assertStringNotContainsString(self::LIST, $crawler->filter('select')->html());
        $values['collection_puzzle_action_form']['collection'] = 'My Trefl Collection';
        $browser->request('POST', self::ARRIVED, $values, server: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('not for puzzles you have', (string) $browser->getResponse()->getContent());
        self::assertFalse($this->isDone(CollectionItemFixture::ITEM_17));

        $values['collection_puzzle_action_form']['collection'] = CollectionFixture::COLLECTION_PUBLIC;
        $browser->request('POST', self::ARRIVED, $values, server: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('1 of 3 arrived', $stream);
        self::assertStringContainsString('/en/collection/' . CollectionFixture::COLLECTION_PUBLIC, $stream);
        self::assertTrue($this->isDone(CollectionItemFixture::ITEM_17));
        self::assertSame(1, $this->itemsIn(CollectionFixture::COLLECTION_PUBLIC, PuzzleFixture::PUZZLE_1000_04));
    }

    public function testWithoutAMembershipItArrivesInTheMainCollection(): void
    {
        $browser = $this->owner('ordered');
        $this->database()->executeStatement('DELETE FROM membership WHERE player_id = :owner', ['owner' => self::OWNER]);

        $crawler = $browser->request('GET', self::ARRIVED);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="arrived-form"] select'));
        $values = $crawler->filter('[data-testid="arrived-form"]')->form()->getPhpValues();
        $values['collection_puzzle_action_form'] = [...(array) ($values['collection_puzzle_action_form'] ?? []), 'collection' => CollectionFixture::COLLECTION_PUBLIC];
        $browser->request('POST', self::ARRIVED, $values, server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseRedirects(self::PAGE);
        self::assertSame(0, $this->itemsIn(CollectionFixture::COLLECTION_PUBLIC, PuzzleFixture::PUZZLE_1000_04));
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM collection_item WHERE collection_id IS NULL AND player_id = :owner AND puzzle_id = :puzzle', ['owner' => self::OWNER, 'puzzle' => PuzzleFixture::PUZZLE_1000_04]));
    }

    public function testTheSoldDialogOffersTheMembersSoldList(): void
    {
        $browser = $this->owner('owned');
        $url = '/en/sell-swap/' . SellSwapListItemFixture::SELLSWAP_01 . '/mark-sold';
        self::assertCount(0, $browser->request('GET', $url)->filter('[data-testid="sold-list"]'), 'Without such a list nothing is asked');

        $this->database()->update('collection', ['type' => 'sold'], ['id' => self::LIST]);
        $crawler = $browser->request('GET', $url);
        self::assertStringContainsString('Also add it to My Trefl Collection', $crawler->filter('[data-testid="sold-list"]')->text());
        self::assertNull($crawler->filter('[data-testid="sold-list-switch"]')->attr('checked'), 'Offered, never done by itself');

        $values = $crawler->selectButton('Confirm')->form()->getPhpValues();
        $browser->request('POST', $url, [...$values, 'sold_list' => self::LIST], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();
        self::assertSame(1, $this->itemsIn(self::LIST, PuzzleFixture::PUZZLE_500_01));
        self::assertSame(0, $this->itemsIn(CollectionFixture::COLLECTION_PUBLIC, PuzzleFixture::PUZZLE_500_01), 'Sold: gone from the own ones');
    }

    /**
     * SELLSWAP_02 = PUZZLE_500_02, on the list as well: the last copy leaves home, not the list it is on.
     */
    public function testSoldFromAListsPageTheCardStaysThere(): void
    {
        $browser = $this->owner('list');
        $url = '/en/sell-swap/' . SellSwapListItemFixture::SELLSWAP_02 . '/mark-sold';
        $values = $browser->request('GET', $url . '?context=collection-detail&collection_id=' . self::LIST)->selectButton('Confirm')->form()->getPhpValues();

        // Another player's collection, and one that is no sold list, get nothing - and the sale goes through
        $browser->request('POST', $url, [...$values, 'sold_list' => CollectionFixture::COLLECTION_FAVORITES], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html', 'HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('action="replace" target="library-collection-' . PuzzleFixture::PUZZLE_500_02 . '"', $stream);
        self::assertStringNotContainsString('action="remove" target="library-collection-', $stream);
        self::assertSame(1, $this->itemsIn(self::LIST, PuzzleFixture::PUZZLE_500_02));
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item WHERE id = :id', ['id' => SellSwapListItemFixture::SELLSWAP_02]));
    }

    /**
     * PUZZLE_9000 is on the owner's wishlist, to leave it once she has the puzzle, and in no collection.
     */
    public function testAPuzzleOnAListIsNowhereSaidToBeInTheCollection(): void
    {
        $browser = $this->owner('practice');
        $add = '/en/collections/' . PuzzleFixture::PUZZLE_9000 . '/add';
        $form = ['collection_puzzle_action_form' => ['collection' => self::LIST, 'collectionVisibility' => 'private']];
        $stream = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html'];

        // From the wishlist: the wish stays. After a result: the offer to add it to the own ones stays
        foreach (['list' => 'library-wishlist-' . PuzzleFixture::PUZZLE_9000, 'recap' => 'In your collection'] as $context => $gone) {
            $this->database()->delete('collection_item', ['collection_id' => self::LIST, 'puzzle_id' => PuzzleFixture::PUZZLE_9000]);
            $browser->request('POST', $add, [...$form, 'context' => $context], server: $stream);
            self::assertResponseIsSuccessful($context);
            self::assertStringContainsString('My Trefl Collection', (string) $browser->getResponse()->getContent());
            self::assertStringNotContainsString($gone, (string) $browser->getResponse()->getContent());
        }

        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM wish_list_item WHERE player_id = :owner AND puzzle_id = :puzzle', ['owner' => self::OWNER, 'puzzle' => PuzzleFixture::PUZZLE_9000]));
        $badges = '.puzzle-toggles-' . PuzzleFixture::PUZZLE_9000;
        $onAList = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_9000)->filter($badges);
        self::assertCount(1, $onAList);
        self::assertCount(0, $onAList->filter('.is-on[data-toggle="collection"]'));

        // The same with a collection of her own puzzles
        $browser->request('POST', $add, [...$form, 'context' => 'list', 'collection_puzzle_action_form' => ['collection' => CollectionFixture::COLLECTION_PUBLIC, 'collectionVisibility' => 'private']], server: $stream);
        self::assertStringContainsString('library-wishlist-' . PuzzleFixture::PUZZLE_9000, (string) $browser->getResponse()->getContent());
        self::assertCount(1, $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_9000)->filter($badges . ' .is-on[data-toggle="collection"]'));
    }

    /**
     * What a type adds to the page is one statement (a Wishlist: four), however many puzzles are on the list or finished.
     */
    public function testATypeCostsOneStatementWhateverTheSize(): void
    {
        $browser = $this->owner('list');
        $browser->request('GET', self::PAGE);
        $plain = $this->statementsOfThePage($browser, 'list');
        // Done or the practice times: one; a Wishlist also its offers, who could lend and the open asks
        $costs = ['owned' => 0, 'wishlist' => 4, 'ordered' => 1, 'to_do' => 1, 'practice' => 1, 'sold' => 0];
        $few = [];

        foreach ($costs as $type => $more) {
            $few[$type] = $this->statementsOfThePage($browser, $type);
            self::assertLessThanOrEqual($plain + $more, $few[$type], $type);
        }

        // Twelve more, every other one finished
        $this->database()->executeStatement(
            "INSERT INTO collection_item (id, collection_id, player_id, puzzle_id, added_at, done_at)
            SELECT gen_uuid_v7(), :list, :owner, p.id, p.added_at, CASE WHEN row_number() OVER (ORDER BY p.id) % 2 = 0 THEN p.added_at END
            FROM puzzle p
            WHERE p.id NOT IN (SELECT puzzle_id FROM collection_item WHERE collection_id = :list)
            ORDER BY p.id LIMIT 12",
            ['list' => self::LIST, 'owner' => self::OWNER],
        );

        // + 1: enough puzzles for the filters, so the logos of the brand filter are read, one statement for all brands (GetBrandLogos)
        foreach (array_keys($costs) as $type) {
            self::assertLessThanOrEqual($few[$type] + 1, $this->statementsOfThePage($browser, $type), $type . ' with more puzzles');
        }
    }

    private function statementsOfThePage(KernelBrowser $browser, string $type): int
    {
        $this->database()->update('collection', ['type' => $type], ['id' => self::LIST]);
        $this->startCountingQueries($browser);
        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful($type);

        return $this->queryCount($browser);
    }

    private function owner(string $type): KernelBrowser
    {
        $browser = self::createClient();
        $this->database()->update('collection', ['type' => $type], ['id' => self::LIST]);
        TestingLogin::asPlayer($browser, self::OWNER);

        return $browser;
    }

    private function tokenOf(Crawler $page, string $action): string
    {
        return (string) $page->filter('form[action="' . $action . '"] input[name="_token"]')->attr('value');
    }

    private function post(KernelBrowser $browser, string $url, string $token, bool $stream = false): void
    {
        $browser->request('POST', $url, ['_token' => $token], server: ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => $stream ? 'text/vnd.turbo-stream.html' : 'text/html']);
    }

    private function isDone(string $itemId): mixed
    {
        return $this->database()->fetchOne('SELECT done_at IS NOT NULL FROM collection_item WHERE id = :id', ['id' => $itemId]);
    }

    private function itemsIn(string $collectionId, string $puzzleId): mixed
    {
        return $this->database()->fetchOne('SELECT COUNT(*) FROM collection_item WHERE collection_id = :collection AND puzzle_id = :puzzle', ['collection' => $collectionId, 'puzzle' => $puzzleId]);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
