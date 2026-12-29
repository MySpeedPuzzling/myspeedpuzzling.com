<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LentPuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\RowMenus;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Remove" in a puzzle's ⋯ list (docs/features/undo.md): nothing is lost = at once, with Undo that brings the very same item
 * back; something of the player's goes too = a question that names it.
 */
final class AskOnlyWhenLostTest extends WebTestCase
{
    use BorrowSeeding;

    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PUZZLE = PuzzleFixture::PUZZLE_6000;
    private const string SECOND = PuzzleFixture::PUZZLE_5000;
    private const string LIST = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string WISHLIST_PAGE = '/en/wish-list/' . self::PLAYER;
    private const string LIST_PAGE = '/en/collection/' . self::LIST;
    private const string UNDO = '.floating-message form[data-undo]';
    private const array STREAM = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];

    private KernelBrowser $browser;
    private Connection $database;
    private string $name;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);

        foreach (['collection_item', 'wish_list_item', 'sell_swap_list_item'] as $table) {
            $this->database->delete($table, ['player_id' => self::PLAYER]);
        }

        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true WHERE id IN (:a, :b)', ['a' => self::PUZZLE, 'b' => self::SECOND]);
        $name = $this->database->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => self::PUZZLE]);
        self::assertIsString($name);
        $this->name = $name;
        TestingLogin::asPlayer($this->browser, self::PLAYER);
    }

    public function testAWishLeavesItsListAndComesBackAsTheSameOne(): void
    {
        foreach ([self::PUZZLE, self::SECOND] as $puzzleId) {
            $this->seedWished(self::PLAYER, $puzzleId);
        }

        $this->database->executeStatement("UPDATE wish_list_item SET added_at = '2020-05-05 10:00:00', remove_on_collection_add = true WHERE puzzle_id = :z AND player_id = :p", $this->ids());
        $before = $this->rows('wish_list_item');

        $form = $this->lineOf($this->browser->request('GET', self::WISHLIST_PAGE), 'wishlist', '/remove-from-wish-list/');
        self::assertNull($form->attr('data-turbo-confirm'));
        $gone = $this->send($form);

        self::assertSame([], $this->rows('wish_list_item'));
        self::assertCount(1, $gone->filter('turbo-stream[action="take_off"][target="library-wishlist-' . self::PUZZLE . '"]:not([empties])'));
        self::assertSame($this->name . ' left your wishlist', $this->said($gone));
        self::assertSame('1 puzzle', $gone->filter('turbo-stream[target="wishlist-count"]')->text());

        $undo = $gone->filter(self::UNDO);
        $back = $this->send($undo);
        self::assertSame($before, $this->rows('wish_list_item'));
        self::assertCount(1, $back->filter('turbo-stream[action="put_back"][target="library-wishlist-' . self::PUZZLE . '"][within="wishlist-list-container"]'));
        self::assertSame($this->name . ' is back on your wishlist', $this->said($back));
        self::assertSame('2 puzzles', $back->filter('turbo-stream[target="wishlist-count"]')->text());

        // Twice, or wished for again elsewhere since: that one stays as it is
        $this->database->executeStatement("UPDATE wish_list_item SET remove_on_collection_add = false WHERE puzzle_id = :z AND player_id = :p", $this->ids());
        $since = $this->rows('wish_list_item');
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->send($undo);
        self::assertSame($since, $this->rows('wish_list_item'));
    }

    public function testTheLastWishLeavesTheEmptyListBehind(): void
    {
        $this->database->update('puzzle', ['name' => 'Weihnachtsmarktbudenbesitzerversammlung am Marienplatz bei Schneefall'], ['id' => self::PUZZLE]);
        $this->seedWished(self::PLAYER, self::PUZZLE);

        $gone = $this->send($this->lineOf($this->browser->request('GET', self::WISHLIST_PAGE), 'wishlist', '/remove-from-wish-list/'));

        self::assertSame('Weihnachtsmarktbudenbesitzerversammlung am Marienplatz bei… left your wishlist', $this->said($gone));
        $stream = $gone->filter('turbo-stream[action="take_off"][empties="wishlist-list-container"]');
        self::assertCount(1, $stream);
        self::assertCount(1, $stream->filter('.nothing-here'));
    }

    public function testAPuzzleLeavesACollectionAndComesBackAsTheSameItem(): void
    {
        $this->database->update('collection', ['type' => 'to_do'], ['id' => self::LIST]);
        $this->seedOwned(self::PLAYER, self::PUZZLE, self::LIST);
        $this->database->executeStatement("UPDATE collection_item SET added_at = '2020-05-05 10:00:00', open_since = '2021-06-06 11:00:00' WHERE puzzle_id = :z AND player_id = :p", $this->ids());
        $before = $this->rows('collection_item');

        $form = $this->lineOf($this->browser->request('GET', self::LIST_PAGE), 'collection', '/remove-at-once');
        self::assertNull($form->attr('data-turbo-confirm'));
        $gone = $this->send($form);

        self::assertSame([], $this->rows('collection_item'));
        self::assertCount(1, $gone->filter('turbo-stream[action="take_off"][target="library-collection-' . self::PUZZLE . '"][empties="collection-list-container"]'));
        self::assertStringStartsWith($this->name . ' left ', $this->said($gone));

        $back = $this->send($gone->filter(self::UNDO));
        self::assertSame($before, $this->rows('collection_item'));
        self::assertCount(1, $back->filter('turbo-stream[action="put_back"][target="library-collection-' . self::PUZZLE . '"]'));

        // The card on the page is the item: added anew since, it is another one and is drawn after it is back
        $this->database->executeStatement('UPDATE collection_item SET id = :new WHERE puzzle_id = :z AND player_id = :p', ['new' => Uuid::uuid7()->toString(), ...$this->ids()]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $again = $this->send($gone->filter(self::UNDO));
        self::assertCount(1, $this->rows('collection_item'));
        self::assertSame(['replace', 'put_back', 'replace'], $again->filter('turbo-stream[target="library-collection-' . self::PUZZLE . '"]')->each(static fn (Crawler $stream): string => (string) $stream->attr('action')));
    }

    /** In two collections: only the named one is left, and a card that stays on the page is drawn as it is now */
    public function testALineRemovesFromTheListItNames(): void
    {
        $this->seedOwned(self::PLAYER, self::PUZZLE);
        $this->seedOwned(self::PLAYER, self::PUZZLE, self::LIST);
        $before = $this->rows('collection_item');

        $page = RowMenus::opened($this->browser->request('GET', self::LIST_PAGE));
        $lines = $page->filter('#library-collection-' . self::PUZZLE . ' form[action$="/remove-at-once"]');
        self::assertCount(2, $lines);
        $main = $lines->reduce(static fn (Crawler $form): bool => $form->filter('input[name="collectionId"]')->attr('value') === '__system_collection__');
        $gone = $this->send($main);

        self::assertSame([self::LIST], array_column($this->rows('collection_item'), 'collection_id'));
        self::assertCount(0, $gone->filter('turbo-stream[action="take_off"]'));
        self::assertCount(1, $gone->filter('turbo-stream[action="replace"][target="library-collection-' . self::PUZZLE . '"] form[action$="/remove-at-once"]'));

        $this->send($gone->filter(self::UNDO));
        self::assertEqualsCanonicalizing($before, $this->rows('collection_item'));

        // Unsolved puzzles: it is there as long as it is in one of them
        $page = RowMenus::opened($this->browser->request('GET', '/en/unsolved-puzzles/' . self::PLAYER));
        $first = $this->send($page->filter('#library-unsolved-' . self::PUZZLE . ' form[action$="/remove-at-once"]')->first());
        $card = 'turbo-stream[target="library-unsolved-' . self::PUZZLE . '"]';
        self::assertCount(0, $first->filter('turbo-stream[action="take_off"]'));
        $second = $this->send($first->filter($card . ' form[action$="/remove-at-once"]'));
        self::assertCount(1, $second->filter($card . '[action="take_off"]'));
        self::assertCount(1, $this->send($second->filter(self::UNDO))->filter($card . '[action="put_back"]'));
    }

    /** The question says exactly what goes, and a page older than what was written asks after all */
    public function testWhatIsLostIsNamed(): void
    {
        $this->seedOwned(self::PLAYER, self::PUZZLE, self::LIST);
        $item = ['id' => $this->rows('collection_item')[0]['id']];
        $bare = $this->lineOf($this->browser->request('GET', self::LIST_PAGE), 'collection', '/remove-at-once');
        $title = 'Remove ' . $this->name . '?';
        $forGood = " You can't take it back.";

        $this->database->update('collection_item', ['comment' => 'From grandma'], $item);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $kept = $this->send($bare);
        self::assertCount(1, $this->rows('collection_item'));
        self::assertCount(0, $kept->filter(self::UNDO));
        self::assertStringContainsString('look again', $this->said($kept));
        self::assertSame($title . ' Your comment goes with it.' . $forGood, $kept->filter('form[action$="/remove"][data-turbo-confirm]')->attr('data-turbo-confirm'));

        for ($photos = 0; $photos < 3; $photos++) {
            $this->seedPhoto($item['id']);
        }

        self::assertSame($title . ' Your comment and 3 photos of your copy go with it.' . $forGood, $this->question());

        $this->database->executeStatement("UPDATE collection_item SET comment = NULL, copies = 2, custom_values = '{\"0196b1a0-0000-7000-8000-000000000001\": \"shelf 3\"}' WHERE id = :id", $item);
        self::assertSame($title . ' All 2 copies, 3 photos of your copy and what is in your own fields go with it.' . $forGood, $this->question());

        // Nothing of theirs goes, but its offer and its loan are a reason to look twice
        $this->database->delete('copy_photo', ['collection_item_id' => $item['id']]);
        $this->database->executeStatement('UPDATE collection_item SET copies = 1, custom_values = NULL WHERE id = :id', $item);
        $this->seedListing(self::PLAYER, self::PUZZLE);
        self::assertStringEndsWith('Your offer stays on your sell/swap list.', $this->question());

        // On a list of puzzles they do not own neither has anything to do with it
        $this->database->update('collection', ['type' => 'to_do'], ['id' => self::LIST]);
        $this->lineOf($this->browser->request('GET', self::LIST_PAGE), 'collection', '/remove-at-once');
    }

    public function testSeveralTickedPuzzlesSayHowManyHoldSomething(): void
    {
        foreach ([self::PUZZLE, self::SECOND] as $puzzleId) {
            $this->seedOwned(self::PLAYER, $puzzleId, self::LIST);
        }

        $ask = fn (string $url): string => $this->browser->request('POST', $url, ['puzzleIds' => [self::PUZZLE, self::SECOND]], server: ['HTTP_TURBO_FRAME' => 'modal-frame'])->filter('.question-text')->text();
        $places = ['/en/collections/' . self::LIST . '/selected/remove', '/en/my-lists/unsolved/selected/remove'];

        foreach ($places as $url) {
            self::assertStringNotContainsString('have your', $ask($url));
        }

        $this->database->executeStatement("UPDATE collection_item SET comment = 'From grandma', copies = 2 WHERE puzzle_id = :z AND player_id = :p", $this->ids());

        foreach ($places as $url) {
            self::assertStringEndsWith("1 of 2 has your comments or copies. These go too. You can't take it back.", $ask($url));
        }
    }

    /** Somebody else signed in on another tab: the Undo on this one is not theirs */
    public function testAnUndoIsOnlyForThePlayerItWasMadeFor(): void
    {
        $this->seedWished(self::PLAYER, self::PUZZLE);
        $this->seedOwned(self::PLAYER, self::PUZZLE, self::LIST);
        $wish = $this->send($this->lineOf($this->browser->request('GET', self::WISHLIST_PAGE), 'wishlist', '/remove-from-wish-list/'))->filter(self::UNDO);
        $item = $this->send($this->lineOf($this->browser->request('GET', self::LIST_PAGE), 'collection', '/remove-at-once'))->filter(self::UNDO);
        $page = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        $wished = $this->send($page->filter('form[data-puzzle-toggle="wish"]'))->filter(self::UNDO);
        $added = $this->send($page->filter('form[data-puzzle-toggle="collection"]'))->filter(self::UNDO);
        $other = ['p' => PlayerFixture::PLAYER_REGULAR, 'z' => self::PUZZLE];

        foreach (['wish_list_item', 'collection_item'] as $table) {
            $this->database->delete($table, ['player_id' => $other['p'], 'puzzle_id' => $other['z']]);
        }

        TestingLogin::asPlayer($this->browser, $other['p']);

        foreach ([$wish, $item, $wished, $added] as $undo) {
            $this->post($undo);
            self::assertResponseStatusCodeSame(409);
        }

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM wish_list_item WHERE player_id = :p AND puzzle_id = :z', $other));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM collection_item WHERE player_id = :p AND puzzle_id = :z', $other));
    }

    /** Whoever sends the id of a puzzle that is on no list of theirs is not told its name */
    public function testNothingRemovedNamesNothing(): void
    {
        foreach (['/en/remove-from-wish-list/' . self::PUZZLE, '/en/collections/' . self::PUZZLE . '/remove', '/en/collections/' . self::PUZZLE . '/remove-at-once'] as $url) {
            $answer = $this->browser->request('POST', $url, ['collectionId' => '__system_collection__'], server: self::STREAM);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString($this->name, $this->said($answer), $url);
            self::assertCount(0, $answer->filter(self::UNDO));
        }
    }

    /**
     * A return deletes the loan with its note: only then it asks, whoever brings it back
     */
    public function testALoanWithANoteAsksBeforeItIsReturned(): void
    {
        $question = function (string $puzzleId, string $loanId): null|string {
            $forms = $this->browser->request('GET', '/en/puzzle/' . $puzzleId)->filter('form[action$="' . $loanId . '"][action*="return"]');
            self::assertGreaterThan(0, $forms->count());
            $asks = array_values(array_unique($forms->each(static fn (Crawler $form): string => (string) $form->attr('data-turbo-confirm'))));
            self::assertCount(1, $asks, 'every list of the page asks the same');

            return $asks[0] === '' ? null : $asks[0];
        };
        // The lender is the owner: it comes back to them
        $asks = 'Mark 1 puzzle as returned? The note about this loan is deleted. This can\'t be undone.';

        self::assertSame($asks, $question(PuzzleFixture::PUZZLE_2000, LentPuzzleFixture::LENT_01));

        $list = RowMenus::opened($this->browser->request('GET', '/en/lend-borrow-list/' . self::PLAYER));
        self::assertSame($asks, $list->filter('form[action$="' . LentPuzzleFixture::LENT_01 . '"][action*="return"]')->first()->attr('data-turbo-confirm'));
        self::assertNull($list->filter('form[action$="' . LentPuzzleFixture::LENT_02 . '"][action*="return"]')->first()->attr('data-turbo-confirm'), 'no note, nothing is lost');

        $this->database->executeStatement("UPDATE lent_puzzle SET notes = '  ' WHERE id = :id", ['id' => LentPuzzleFixture::LENT_01]);
        self::assertNull($question(PuzzleFixture::PUZZLE_2000, LentPuzzleFixture::LENT_01));

        // Borrowed: the note is theirs to read as well
        self::assertNull($question(PuzzleFixture::PUZZLE_3000, LentPuzzleFixture::LENT_06));
        $this->database->executeStatement("UPDATE lent_puzzle SET notes = 'One piece is missing' WHERE id = :id", ['id' => LentPuzzleFixture::LENT_06]);
        $this->database->update('puzzle', ['name' => str_repeat('Weihnachtsmarkt ', 9)], ['id' => PuzzleFixture::PUZZLE_3000]);
        self::assertSame(
            'Return Weihnachtsmarkt Weihnachtsmarkt Weihnachtsmarkt Weihnachtsm… to its owner? The note about this loan is deleted. This can\'t be undone.',
            $question(PuzzleFixture::PUZZLE_3000, LentPuzzleFixture::LENT_06),
            'a long name is cut as in the messages',
        );

        // Said to the lender, who is the owner: true for both sides
        self::assertSame('1 puzzle returned.', $this->said($this->send($list->filter('form[action$="' . LentPuzzleFixture::LENT_02 . '"][action*="return"]')->first())));
    }

    private function question(): string
    {
        $form = $this->lineOf($this->browser->request('GET', self::LIST_PAGE), 'collection', '/collections/' . self::PUZZLE . '/remove');
        self::assertSame('Remove', $form->attr('data-native-confirm-button'));

        return (string) $form->attr('data-turbo-confirm');
    }

    private function lineOf(Crawler $page, string $list, string $action): Crawler
    {
        self::assertResponseIsSuccessful();
        $forms = RowMenus::opened($page)->filter('#library-' . $list . '-' . self::PUZZLE . ' form[action*="' . $action . '"]');
        self::assertCount(1, $forms, $action);

        return $forms;
    }

    private function said(Crawler $stream): string
    {
        return trim($stream->filter('.floating-message [data-floating-message-text]')->text());
    }

    private function send(Crawler $form): Crawler
    {
        $answer = $this->post($form);
        self::assertResponseIsSuccessful();

        return $answer;
    }

    private function post(Crawler $form): Crawler
    {
        self::assertCount(1, $form);
        $fields = [];

        foreach ($form->filter('input[type="hidden"]')->each(static fn (Crawler $input): array => [(string) $input->attr('name'), (string) $input->attr('value')]) as [$name, $value]) {
            $fields[$name] = $value;
        }

        return $this->browser->request('POST', (string) $form->attr('action'), $fields, server: self::STREAM);
    }

    private function seedPhoto(string $itemId): void
    {
        $this->database->executeStatement(
            "INSERT INTO copy_photo (id, path, thumbnail_path, position, created_at, player_id, collection_item_id) VALUES (:id, 'private/copies/x/a.jpg', 'private/copies/x/b.jpg', 0, '2026-01-01', :player, :item)",
            ['id' => Uuid::uuid7()->toString(), 'player' => self::PLAYER, 'item' => $itemId],
        );
    }

    /**
     * @return list<array{id: string, collection_id: null|string}>
     */
    private function rows(string $table): array
    {
        $collection = $table === 'collection_item' ? 'collection_id, open_since' : 'NULL AS collection_id, remove_on_collection_add';
        /** @var list<array{id: string, collection_id: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative("SELECT id, added_at, {$collection} FROM {$table} WHERE player_id = :p AND puzzle_id = :z ORDER BY id", $this->ids());

        return $rows;
    }

    /**
     * @return array{p: string, z: string}
     */
    private function ids(): array
    {
        return ['p' => self::PLAYER, 'z' => self::PUZZLE];
    }
}
