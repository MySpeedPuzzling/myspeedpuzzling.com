<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Query\GetPuzzleCollections;
use SpeedPuzzling\Web\Results\PuzzleCollectionOverview;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BareCollectionItem;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The puzzle page's four switches (docs/features/puzzle-page.md "The four switches"): what one tap changes, what its Undo
 * brings back, and what is never changed by one tap.
 */
final class PuzzleTogglesTest extends WebTestCase
{
    use BorrowSeeding;

    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PUZZLE = PuzzleFixture::PUZZLE_6000;
    private const string PAGE = '/en/puzzle/' . self::PUZZLE;
    private const string ADD = '/en/collections/' . self::PUZZLE . '/add-at-once';
    private const string REMOVE = '/en/collections/' . self::PUZZLE . '/remove-at-once';
    // The page's own four; a stream carries the heart of the puzzle's card as well (PuzzleCardControllerTest)
    private const string WISH = '.puzzle-status-toggles [data-puzzle-toggle="wish"]';
    private const string COLLECTION = '[data-puzzle-toggle="collection"]';
    private const array STREAM = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);

        foreach (['collection_item', 'wish_list_item', 'sell_swap_list_item'] as $table) {
            $this->database->delete($table, ['player_id' => self::PLAYER, 'puzzle_id' => self::PUZZLE]);
        }

        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true WHERE id = :id', ['id' => self::PUZZLE]);
        TestingLogin::asPlayer($this->browser, self::PLAYER);
    }

    public function testAGuestHasNoSwitches(): void
    {
        $this->browser->getCookieJar()->clear();
        self::assertCount(0, $this->browser->request('GET', self::PAGE)->filter('.puzzle-status-toggles'));

        // And nothing to write with
        $this->browser->request('POST', self::ADD, server: self::STREAM);
        self::assertNotSame(200, $this->browser->getResponse()->getStatusCode());
        self::assertSame([], $this->items());
    }

    public function testOneTapWishesAndUndoTakesItBack(): void
    {
        $page = $this->browser->request('GET', self::PAGE);
        self::assertSame(['Not solved', 'Wishlist', 'Collection', 'Sell or lend'], $this->words($page));

        $stream = $this->send($page, self::WISH);
        self::assertSame([true], $this->database->fetchFirstColumn('SELECT remove_on_collection_add FROM wish_list_item WHERE player_id = :p AND puzzle_id = :z', $this->ids()));
        self::assertStringContainsString('On wishlist', $stream->html());
        self::assertCount(1, $stream->filter('.floating-message form[data-undo]'));

        $undone = $this->send($stream, '.floating-message form[data-undo]');
        self::assertSame(0, $this->wishes());
        self::assertCount(0, $undone->filter('.floating-message'), 'the switch says it all');
        self::assertCount(1, $undone->filter(self::WISH . '[action$="/add"]'));
    }

    /** Taken out and wished for again while the message still stands (another tab): the new wish is not the one it was made for */
    public function testUndoOfAnAddedWishLeavesANewerWishAlone(): void
    {
        $added = $this->send($this->browser->request('GET', self::PAGE), self::WISH);
        $wishId = 'SELECT id FROM wish_list_item WHERE player_id = :p AND puzzle_id = :z';
        $first = $this->database->fetchOne($wishId, $this->ids());

        $this->send($this->browser->request('GET', self::PAGE), self::WISH);
        self::assertSame(0, $this->wishes());
        $this->send($this->browser->request('GET', self::PAGE), self::WISH);
        $second = $this->database->fetchOne($wishId, $this->ids());
        self::assertNotSame($first, $second);

        $answer = $this->send($added, '.floating-message form[data-undo]');

        self::assertSame($second, $this->database->fetchOne($wishId, $this->ids()));
        self::assertSame('That could not be undone.', trim($answer->filter('.floating-message [data-floating-message-text]')->text()));
        self::assertCount(1, $answer->filter(self::WISH . '[action*="/remove-from-wish-list/"]'), 'the switch is on');

        // Gone already: nothing to say
        $this->database->delete('wish_list_item', ['id' => $second]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertCount(0, $this->send($added, '.floating-message form[data-undo]')->filter('.floating-message'));
    }

    /** An older page still offers to add what is wished for: that tap adds nothing, so it offers no Undo */
    public function testATapThatAddsNoWishOffersNoUndo(): void
    {
        $page = $this->browser->request('GET', self::PAGE);
        $this->seedWished(self::PLAYER, self::PUZZLE);

        self::assertCount(0, $this->send($page, self::WISH)->filter('form[data-undo]'));
        self::assertSame(1, $this->wishes());
    }

    /** Undo brings the very same wish back: when it was made and "keep it when I add the puzzle" */
    public function testUndoOfARemovedWishKeepsWhatWasInIt(): void
    {
        $this->seedWished(self::PLAYER, self::PUZZLE);
        $this->database->executeStatement("UPDATE wish_list_item SET added_at = '2020-05-05 10:00:00', remove_on_collection_add = false WHERE player_id = :p AND puzzle_id = :z", $this->ids());

        $stream = $this->send($this->browser->request('GET', self::PAGE), self::WISH);
        self::assertSame(0, $this->wishes());
        $this->send($stream, '.floating-message form[data-undo]');

        self::assertSame(
            ['added_at' => '2020-05-05 10:00:00', 'remove_on_collection_add' => false],
            $this->database->fetchAssociative('SELECT added_at, remove_on_collection_add FROM wish_list_item WHERE player_id = :p AND puzzle_id = :z', $this->ids()),
        );
    }

    /**
     * The add takes the wish away and finishes the Ordered list that waited for it - its Undo gives both back as they were
     */
    public function testUndoOfAnAddRestoresWhatTheAddDidOnItsOwn(): void
    {
        $this->seedWished(self::PLAYER, self::PUZZLE);
        $this->database->executeStatement("UPDATE wish_list_item SET added_at = '2020-05-05 10:00:00', remove_on_collection_add = true WHERE player_id = :p AND puzzle_id = :z", $this->ids());
        $this->database->update('collection', ['type' => 'ordered'], ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
        $this->seedOwned(self::PLAYER, self::PUZZLE, CollectionFixture::COLLECTION_STRIPE_TREFL);
        $waiting = $this->items();
        self::assertCount(1, $waiting);
        self::assertNull($waiting[0]['done_at']);

        $page = $this->browser->request('GET', self::PAGE);
        self::assertStringContainsString('Ordered', $page->filter('.puzzle-pills-' . self::PUZZLE)->text());
        $stream = $this->send($page, self::COLLECTION);

        self::assertCount(2, $this->items());
        self::assertSame(0, $this->wishes());
        self::assertStringNotContainsString('Ordered', $stream->filter('turbo-stream[targets=".puzzle-pills-' . self::PUZZLE . '"]')->html());
        self::assertCount(1, $stream->filter('.floating-message a[data-turbo-frame="modal-frame"]'), 'Add details');

        $this->send($stream, '.floating-message form[data-undo]');

        self::assertSame($waiting, $this->items());
        self::assertSame(['2020-05-05 10:00:00'], $this->database->fetchFirstColumn('SELECT added_at FROM wish_list_item WHERE player_id = :p AND puzzle_id = :z AND remove_on_collection_add', $this->ids()));
    }

    public function testOneTapTakesABareItemOutAndUndoPutsItBack(): void
    {
        $this->seedOwned(self::PLAYER, self::PUZZLE, CollectionFixture::COLLECTION_PUBLIC);
        $this->database->executeStatement("UPDATE collection_item SET added_at = '2021-02-03 04:05:06' WHERE player_id = :p AND puzzle_id = :z", $this->ids());
        $this->seedWished(self::PLAYER, self::PUZZLE);
        $this->database->executeStatement('UPDATE wish_list_item SET remove_on_collection_add = true WHERE player_id = :p AND puzzle_id = :z', $this->ids());
        $before = $this->items();

        $page = $this->browser->request('GET', self::PAGE);
        self::assertSame('In collection', $this->words($page)[2]);
        $stream = $this->send($page, self::COLLECTION);
        self::assertSame([], $this->items());
        $this->send($stream, '.floating-message form[data-undo]');

        self::assertSame($before, $this->items());
        self::assertSame(1, $this->wishes(), 'put back is not "added": a wish stays');
    }

    /**
     * What would be lost, or is a question, has no form of one tap - and a page that is older than it is refused by the server
     */
    public function testWhatHoldsMoreNeverGoesAtOneTap(): void
    {
        $this->seedOwned(self::PLAYER, self::PUZZLE);
        $itemId = $this->items()[0]['id'];
        $copy = ['id' => $itemId];
        $holds = [
            'a comment' => fn () => $this->database->update('collection_item', ['comment' => 'From grandma'], $copy),
            'two copies' => fn () => $this->database->update('collection_item', ['copies' => 2], $copy),
            'own values' => fn () => $this->database->update('collection_item', ['custom_values' => '{"0196b1a0-0000-7000-8000-000000000001": "shelf 3"}'], $copy),
            'a photo' => fn () => $this->seedPhoto($itemId),
            'somebody else added it' => fn () => $this->database->executeStatement('UPDATE collection_item SET added_by_someone_else = true WHERE id = :id', $copy),
            'a second collection' => fn () => $this->seedOwned(self::PLAYER, self::PUZZLE, CollectionFixture::COLLECTION_PUBLIC),
            'an offer' => fn () => $this->seedListing(self::PLAYER, self::PUZZLE),
            'a loan' => fn () => $this->seedLentOut(self::PLAYER, self::PUZZLE),
        ];

        $page = $this->browser->request('GET', self::PAGE);
        self::assertCount(1, $page->filter(self::COLLECTION), 'control: a bare item goes at one tap');

        foreach ($holds as $what => $write) {
            $this->database->beginTransaction();
            $write();
            $items = $this->items();
            self::getContainer()->get(EntityManagerInterface::class)->clear();

            $now = $this->browser->request('GET', self::PAGE);
            self::assertCount(0, $now->filter(self::COLLECTION), $what);
            self::assertStringContainsString('In collection', $now->filter('button[data-toggle="collection"][data-bs-toggle="dropdown"]')->text(), $what);

            $answer = $this->browser->request('POST', self::REMOVE, server: self::STREAM);
            self::assertResponseIsSuccessful($what);
            self::assertSame($items, $this->items(), $what);
            self::assertCount(0, $answer->filter('.floating-message form[data-undo]'), $what);
            self::assertStringContainsString('There is more to it here', $answer->filter('.floating-message')->text(), $what);

            // Written between the tap that added it and its Undo: it stays too
            if ($what !== 'a second collection') {
                $this->browser->request('POST', self::ADD . '/undo', ['undoFor' => self::PLAYER, 'itemId' => $itemId], server: self::STREAM);
                self::assertSame($items, $this->items(), 'undo: ' . $what);
            }

            $this->database->rollBack();
        }

        // Another player's item is nobody's to take out
        $this->database->executeStatement('UPDATE collection_item SET player_id = :other WHERE id = :id', ['other' => PlayerFixture::PLAYER_REGULAR, 'id' => $itemId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->browser->request('POST', self::ADD . '/undo', ['undoFor' => self::PLAYER, 'itemId' => $itemId], server: self::STREAM);
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM collection_item WHERE id = :id', $copy));
        $this->browser->request('POST', self::REMOVE . '/undo', ['undoFor' => self::PLAYER, 'itemId' => $itemId, 'collectionId' => CollectionFixture::COLLECTION_FAVORITES, 'addedAt' => 'nonsense'], server: self::STREAM);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->items(), 'nor somebody else\'s collection to put it into');
    }

    /** The default collection may be a list of puzzles the player does not own: "I have it" goes into the main one then */
    public function testTheTapAddsToTheDefaultCollectionOfOwnedPuzzles(): void
    {
        foreach (['owned' => CollectionFixture::COLLECTION_STRIPE_TREFL, 'to_do' => null] as $type => $goesTo) {
            $this->database->update('collection', ['type' => $type], ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
            $this->database->update('player', ['default_collection_id' => CollectionFixture::COLLECTION_STRIPE_TREFL], ['id' => self::PLAYER]);
            $this->database->delete('collection_item', ['player_id' => self::PLAYER, 'puzzle_id' => self::PUZZLE]);
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            $this->browser->request('POST', self::ADD, server: self::STREAM);
            self::assertResponseIsSuccessful();
            self::assertSame([$goesTo], array_column($this->items(), 'collection_id'), $type);
            // Twice (another tab): nothing more
            $this->browser->request('POST', self::ADD, server: self::STREAM);
            self::assertCount(1, $this->items());
        }

        // Without Turbo: back on the page
        $this->database->delete('collection_item', ['player_id' => self::PLAYER, 'puzzle_id' => self::PUZZLE]);
        $this->browser->request('POST', self::ADD);
        self::assertResponseRedirects(self::PAGE);
    }

    public function testAPuzzleFromABoxAsksFirst(): void
    {
        PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), [self::PUZZLE, PuzzleFixture::PUZZLE_5000]);

        $page = $this->browser->request('GET', self::PAGE);

        self::assertCount(0, $page->filter('.puzzle-status-toggles form'));
        self::assertCount(2, $page->filter('a.puzzle-status-toggle[data-turbo-frame="modal-frame"]'));
    }

    /** SQL draws the switch, PHP decides when it is tapped */
    public function testBareIsSaidOnceForSqlAndPhp(): void
    {
        $this->seedOwned(self::PLAYER, self::PUZZLE);
        $id = $this->items()[0]['id'];
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $changes = [
            ['bare', '', true], ['comment', "comment = 'x'", false], ['empty comment', "comment = ''", true], ['copies', 'copies = 3', false],
            ['values', "custom_values = '{\"0196b1a0-0000-7000-8000-000000000001\": 1}'", false], ['added by another', 'added_by_someone_else = true', false],
        ];

        foreach ($changes as [$what, $set, $bare]) {
            $this->database->executeStatement("UPDATE collection_item SET comment = NULL, copies = 1, custom_values = NULL, added_by_someone_else = false WHERE id = :id", ['id' => $id]);

            if ($set !== '') {
                $this->database->executeStatement('UPDATE collection_item SET ' . $set . ' WHERE id = :id', ['id' => $id]);
            }

            $entityManager->clear();
            $item = $entityManager->find(CollectionItem::class, $id);
            self::assertNotNull($item);
            $read = self::getContainer()->get(GetPuzzleCollections::class)->byPlayerAndPuzzle(self::PLAYER, self::PUZZLE);
            self::assertSame([$bare], array_map(static fn (PuzzleCollectionOverview $row): bool => $row->isBare, $read), 'SQL: ' . $what);
            self::assertSame($bare, BareCollectionItem::is($item, false), 'PHP: ' . $what);
        }

        $this->database->executeStatement('UPDATE collection_item SET comment = NULL, copies = 1, custom_values = NULL, added_by_someone_else = false WHERE id = :id', ['id' => $id]);
        $this->seedPhoto($id);
        self::assertFalse(self::getContainer()->get(GetPuzzleCollections::class)->byPlayerAndPuzzle(self::PLAYER, self::PUZZLE)[0]->isBare);
    }

    private function seedPhoto(string $itemId): void
    {
        $this->database->executeStatement(
            "INSERT INTO copy_photo (id, path, thumbnail_path, position, created_at, player_id, collection_item_id) VALUES (:id, 'private/copies/x/a.jpg', 'private/copies/x/b.jpg', 0, '2026-01-01', :player, :item)",
            ['id' => Uuid::uuid7()->toString(), 'player' => self::PLAYER, 'item' => $itemId],
        );
    }

    private function send(Crawler $page, string $form): Crawler
    {
        // Turbo streams: the markup stands in <template>, which the crawler reads like any element
        $found = $page->filter($form);
        self::assertCount(1, $found, $form);
        $fields = [];

        foreach ($found->filter('input[type="hidden"]')->each(static fn (Crawler $input): array => [(string) $input->attr('name'), (string) $input->attr('value')]) as [$name, $value]) {
            // "awaited[]" - one item at most here
            $fields[str_replace('[]', '[0]', $name)] = $value;
        }

        parse_str(http_build_query($fields), $fields);

        $answer = $this->browser->request('POST', (string) $found->attr('action'), $fields, server: self::STREAM);
        self::assertResponseIsSuccessful();

        return $answer;
    }

    /**
     * @return list<string>
     */
    private function words(Crawler $page): array
    {
        return $page->filter('.puzzle-status-toggle-word')->each(static fn (Crawler $word): string => trim($word->text()));
    }

    /**
     * @return list<array{id: string, collection_id: null|string, added_at: string, done_at: null|string, open_since: null|string}>
     */
    private function items(): array
    {
        /** @var list<array{id: string, collection_id: null|string, added_at: string, done_at: null|string, open_since: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative('SELECT id, collection_id, added_at, done_at, open_since FROM collection_item WHERE player_id = :p AND puzzle_id = :z ORDER BY id', $this->ids());

        return $rows;
    }

    private function wishes(): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM wish_list_item WHERE player_id = :p AND puzzle_id = :z', $this->ids());
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @return array{p: string, z: string}
     */
    private function ids(): array
    {
        return ['p' => self::PLAYER, 'z' => self::PUZZLE];
    }
}
