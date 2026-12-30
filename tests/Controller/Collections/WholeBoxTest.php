<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\RowMenus;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Just this puzzle / The whole box" for a collection and the wishlist, and a full box as one card in a collection
 * (docs/features/multi-box/README.md "As built: part 4"). What the card does in the browser is CollectionFilterScriptTest's.
 */
final class WholeBoxTest extends WebTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string COLLECTION = CollectionFixture::COLLECTION_PUBLIC;
    private const string COLLECTION_PAGE = '/en/collection/' . self::COLLECTION;
    // In the collection
    private const string IN_1 = PuzzleFixture::PUZZLE_1000_03;
    private const string IN_2 = PuzzleFixture::PUZZLE_1000_05;
    private const string IN_3 = PuzzleFixture::PUZZLE_300;
    // In none of the player's collections
    private const string OUT_1 = PuzzleFixture::PUZZLE_6000;
    private const string OUT_2 = PuzzleFixture::PUZZLE_5000;
    private const array STREAM = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];

    private KernelBrowser $browser;
    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
        $this->database->executeStatement('DELETE FROM collection_item WHERE player_id = :player AND puzzle_id IN (:one, :two)', ['player' => self::PLAYER, 'one' => self::OUT_1, 'two' => self::OUT_2]);
        TestingLogin::asPlayer($this->browser, self::PLAYER);
    }

    public function testTheQuestionIsAskedOnlyForAPuzzleFromABox(): void
    {
        $question = fn (string $path): Crawler => $this->browser->request('GET', $path)->filter('input[name="box"]');
        self::assertCount(0, $question('/en/collections/' . self::OUT_1 . '/add'));
        self::assertCount(0, $question('/en/wishlist/' . self::OUT_1 . '/add'));

        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::OUT_1, self::OUT_2, new PuzzleBoxPlace(self::IN_3, wholeAsOne: true)]);

        foreach (['/en/collections/', '/en/wishlist/'] as $path) {
            $choices = $question($path . self::OUT_1 . '/add');
            self::assertSame(['', $boxId], $choices->each(static fn (Crawler $radio): null|string => $radio->attr('value')));
            // Today's flow does not change
            self::assertNotNull($choices->eq(0)->attr('checked'));
        }

        // "All of them as one picture" is another thing than the box
        self::assertCount(0, $question('/en/wishlist/' . self::IN_3 . '/add'));

        // From the box's page the whole box is meant, and there is nothing to choose
        $page = $this->browser->request('GET', '/en/box/' . $boxId);
        $link = (string) $page->filter('[data-testid="add-box"]')->attr('href');
        $dialog = $this->browser->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSame(['hidden', $boxId], [$dialog->filter('input[name="box"]')->attr('type'), $dialog->filter('input[name="box"]')->attr('value')]);
        self::assertSame('box', $dialog->filter('input[name="context"]')->attr('value'));
    }

    public function testTheWholeBoxGoesInOnceWithoutTheOneAsOnePicture(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::OUT_1, self::OUT_2, self::IN_1, new PuzzleBoxPlace(PuzzleFixture::PUZZLE_4000, wholeAsOne: true)]);

        $answer = $this->addToCollection(self::OUT_1, $boxId);
        self::assertStringContainsString('2 puzzles from the box added to', $answer);
        self::assertStringContainsString('1 was already there.', $answer);
        self::assertSame([1, 1, 1, 0], array_map($this->itemsOf(...), [self::OUT_1, self::OUT_2, self::IN_1, PuzzleFixture::PUZZLE_4000]));

        // The same again adds nothing and says so
        $again = $this->addToCollection(self::OUT_1, $boxId);
        self::assertStringContainsString('The whole box is already in', $again);
        self::assertSame(1, $this->itemsOf(self::OUT_1));
    }

    public function testJustThisPuzzleAddsOnePuzzle(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::OUT_1, self::OUT_2]);

        self::assertStringContainsString('Puzzle added to', $this->addToCollection(self::OUT_1, ''));
        self::assertSame([1, 0], array_map($this->itemsOf(...), [self::OUT_1, self::OUT_2]));

        // The collection stays on offer for the rest of the box - and choosing only this puzzle again says it is there
        self::assertStringContainsString('It is already in', $this->addToCollection(self::OUT_1, ''));
        self::assertSame([1, 0], array_map($this->itemsOf(...), [self::OUT_1, self::OUT_2]));
        self::assertStringContainsString('1 puzzle from the box added to', $this->addToCollection(self::OUT_1, $boxId));

        // Complete now: not offered any more
        $dialog = $this->browser->request('GET', '/en/collections/' . self::OUT_1 . '/add');
        self::assertCount(0, $dialog->filter('option[value="' . self::COLLECTION . '"]'));
    }

    public function testThePageBehindTheDialogLearnsOfTheOnePuzzle(): void
    {
        PuzzleBoxSeeding::box($this->messageBus, [self::OUT_1, self::OUT_2]);
        $forget = fn (): int|string => $this->database->executeStatement('DELETE FROM collection_item WHERE player_id = :player AND puzzle_id = :puzzle', ['player' => self::PLAYER, 'puzzle' => self::OUT_1]);

        self::assertStringContainsString('In Collection', $this->addToCollection(self::OUT_1, ''));
        $forget();
        self::assertStringContainsString('In your collection', $this->addToCollection(self::OUT_1, '', context: 'recap'));
        $forget();

        $this->browser->request('POST', '/en/wishlist/' . self::OUT_1 . '/add', ['removeOnCollectionAdd' => '1'], server: self::STREAM);
        self::assertStringContainsString('action="remove" target="library-wishlist-' . self::OUT_1 . '"', $this->addToCollection(self::OUT_1, '', context: 'list'));
    }

    public function testAWishThatStaysKeepsItsCard(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::OUT_1, self::IN_1]);
        $this->database->executeStatement('DELETE FROM wish_list_item WHERE player_id = :player', ['player' => self::PLAYER]);
        // Both wished for, one of them in the collection all along: nothing is added for it, so its wish stays
        foreach ([self::OUT_1, self::IN_1] as $puzzleId) {
            $this->browser->request('POST', '/en/wishlist/' . $puzzleId . '/add', ['removeOnCollectionAdd' => '1'], server: self::STREAM);
        }

        $answer = $this->addToCollection(self::OUT_1, $boxId, context: 'list');
        self::assertStringContainsString('target="library-wishlist-' . self::OUT_1 . '"', $answer);
        self::assertStringNotContainsString('target="library-wishlist-' . self::IN_1 . '"', $answer);
        self::assertSame([self::IN_1], $this->database->fetchFirstColumn('SELECT puzzle_id FROM wish_list_item WHERE player_id = :player', ['player' => self::PLAYER]));
    }

    public function testTheRestOfTheBoxDrawsTheOpenCollectionAgain(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::IN_1, self::OUT_1]);

        // From another collection's page: that one does not change
        self::assertStringNotContainsString('action="refresh"', $this->addToCollection(self::IN_1, $boxId, context: 'collection-detail', openCollectionId: CollectionFixture::COLLECTION_STRIPE_TREFL));
        $this->database->executeStatement('DELETE FROM collection_item WHERE player_id = :player AND puzzle_id = :puzzle', ['player' => self::PLAYER, 'puzzle' => self::OUT_1]);

        self::assertStringContainsString('action="refresh" scroll="preserve"', $this->addToCollection(self::IN_1, $boxId, context: 'collection-detail', openCollectionId: self::COLLECTION));
        $page = $this->browser->request('GET', self::COLLECTION_PAGE);
        self::assertStringContainsString('1 puzzle from the box added to', $page->text());
        self::assertCount(1, $page->filter('.collection-box'));

        // The menu of a card says which collection is open
        self::assertCount(1, RowMenus::opened($page)->filter('#library-collection-' . self::IN_2 . ' a[href="/en/collections/' . self::IN_2 . '/add?context=collection-detail&collection_id=' . self::COLLECTION . '"]'));
    }

    public function testTheWholeBoxIsTickedOnlyWhereThisPuzzleIsAlready(): void
    {
        $complete = PuzzleBoxSeeding::box($this->messageBus, [self::IN_1, self::IN_2], 'Complete');
        $missing = PuzzleBoxSeeding::box($this->messageBus, [self::IN_1, self::OUT_1], 'Missing one');
        $ticked = fn (): null|string => $this->browser->request('GET', '/en/collections/' . self::IN_1 . '/add')->filter('input[name="box"][checked]')->attr('value');

        // Another collection is picked first: only this puzzle
        self::assertSame('', $ticked());

        // The default collection has it: the box that misses something, not the one that is complete
        $this->database->executeStatement('UPDATE player SET default_collection_id = :collection WHERE id = :player', ['collection' => self::COLLECTION, 'player' => self::PLAYER]);
        self::assertSame($missing, $ticked());

        // The main collection has the whole of both and nothing else is picked for the player: no box is ticked for them
        $this->database->executeStatement('UPDATE player SET default_collection_id = NULL WHERE id = :player', ['player' => self::PLAYER]);
        $this->database->executeStatement('DELETE FROM collection_item WHERE player_id = :player AND collection_id IS NULL', ['player' => self::PLAYER]);

        foreach ([$complete, $missing] as $boxId) {
            $this->addToCollection(self::IN_1, $boxId, Collection::SYSTEM_ID);
        }

        $dialog = $this->browser->request('GET', '/en/collections/' . self::IN_1 . '/add');
        self::assertCount(0, $dialog->filter('option[value="' . Collection::SYSTEM_ID . '"]'));
        self::assertGreaterThan(1, $dialog->filter('select option[value]:not([value=""])')->count());
        self::assertSame('', $dialog->filter('input[name="box"][checked]')->attr('value'));
    }

    public function testABoxOfAnotherPuzzleOrOneThatIsGoneAddsThisPuzzleOnly(): void
    {
        $other = PuzzleBoxSeeding::box($this->messageBus, [self::OUT_2, PuzzleFixture::PUZZLE_4000]);

        self::assertStringContainsString('Puzzle added to', $this->addToCollection(self::OUT_1, $other));
        self::assertSame([1, 0, 0], array_map($this->itemsOf(...), [self::OUT_1, self::OUT_2, PuzzleFixture::PUZZLE_4000]));
    }

    public function testAFreePlayerAddsTheWholeBoxToTheMainCollection(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::OUT_1, self::OUT_2]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->addToCollection(self::OUT_1, $boxId, Collection::SYSTEM_ID);
        self::assertSame(2, $this->database->fetchOne('SELECT count(*) FROM collection_item WHERE player_id = :player AND collection_id IS NULL AND puzzle_id IN (:one, :two)', [
            'player' => PlayerFixture::PLAYER_REGULAR, 'one' => self::OUT_1, 'two' => self::OUT_2,
        ]));
    }

    public function testTheWishlistTakesWhatIsMissingAndKeepsItsSwitch(): void
    {
        $this->database->executeStatement('DELETE FROM wish_list_item WHERE player_id = :player', ['player' => self::PLAYER]);
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::OUT_1, self::OUT_2, self::IN_1]);

        $wish = function (array $fields) use ($boxId): string {
            $this->browser->request('POST', '/en/wishlist/' . self::OUT_1 . '/add', ['box' => $boxId, ...$fields], server: self::STREAM);
            self::assertResponseIsSuccessful();

            return (string) $this->browser->getResponse()->getContent();
        };
        self::assertStringContainsString('2 puzzles from the box are now on your wish list.', $wish(['removeOnCollectionAdd' => '1']));
        // The one the player owns is no wish
        self::assertEqualsCanonicalizing([self::OUT_1, self::OUT_2], $this->database->fetchFirstColumn('SELECT puzzle_id FROM wish_list_item WHERE player_id = :player AND remove_on_collection_add', ['player' => self::PLAYER]));
        self::assertStringContainsString('You already have or want all puzzles of this box.', $wish([]));

        // Bought: all of them leave the wishlist page at once
        $answer = $this->addToCollection(self::OUT_1, $boxId, context: 'list');
        self::assertStringContainsString('target="library-wishlist-' . self::OUT_1 . '"', $answer);
        self::assertStringContainsString('target="library-wishlist-' . self::OUT_2 . '"', $answer);
        self::assertSame(0, $this->database->fetchOne('SELECT count(*) FROM wish_list_item WHERE player_id = :player', ['player' => self::PLAYER]));
    }

    public function testAFullBoxIsOneCardInTheCollection(): void
    {
        self::assertCount(0, $this->browser->request('GET', self::COLLECTION_PAGE)->filter('.collection-box, .collection-in-box'));

        // Two of three here: its puzzles stay single cards
        $partial = PuzzleBoxSeeding::box($this->messageBus, [self::IN_3, self::OUT_1]);
        $full = PuzzleBoxSeeding::box($this->messageBus, [self::IN_1, self::IN_2], 'Happy Days');

        $page = $this->browser->request('GET', self::COLLECTION_PAGE);
        $card = $page->filter('.collection-box');
        self::assertCount(1, $card);
        self::assertStringContainsString('Happy Days', $card->text());
        self::assertStringContainsString('2 puzzles', $card->text());
        self::assertSame([self::IN_1, self::IN_2], json_decode((string) $card->attr('data-box-puzzles')));
        self::assertCount(1, $card->filter('[data-collection-selection-target="boxCheckbox"]'));
        self::assertStringNotContainsString($partial, $page->html());

        // Every puzzle keeps its own card behind it, right after the box for the first of them
        self::assertEqualsCanonicalizing([self::IN_1, self::IN_2], $page->filter('.collection-in-box')->each(static fn (Crawler $item): null|string => $item->attr('data-puzzle-id')));
        self::assertStringContainsString('collection-in-box', (string) $card->nextAll()->first()->attr('class'));
        self::assertSame($page->filter('[data-collection-filter-target="item"]')->count() . ' puzzles', $page->filter('#collection-count')->text());

        // Another player: the same card, nothing to select, the ticks are their own
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $visitor = $this->browser->request('GET', self::COLLECTION_PAGE)->filter('.collection-box');
        self::assertCount(1, $visitor);
        self::assertCount(0, $visitor->filter('input'));
        $box = self::getContainer()->get(GetPuzzleBoxes::class)->byId($full);
        self::assertInstanceOf(PuzzleBoxView::class, $box);
        $statuses = self::getContainer()->get(GetUserPuzzleStatuses::class);
        self::assertStringContainsString($box->solvedCount($statuses->byPlayerId(PlayerFixture::PLAYER_REGULAR)) . ' of 2 solved', $visitor->text());

        // A guest is told nothing about solving
        $this->browser->getCookieJar()->clear();
        $guest = $this->browser->request('GET', self::COLLECTION_PAGE)->filter('.collection-box');
        self::assertCount(1, $guest);
        self::assertStringNotContainsString('solved', strtolower($guest->text()));
    }

    public function testABigBoxShowsItsPhotoOnTheCardAndInTheDialog(): void
    {
        $seven = [self::IN_1, self::IN_2, self::IN_3, self::OUT_1, self::OUT_2, PuzzleFixture::PUZZLE_4000, PuzzleFixture::PUZZLE_500_01];
        $boxId = PuzzleBoxSeeding::box($this->messageBus, $seven);
        $pictures = fn (string $url, string $where): array => $this->browser->request('GET', $url)->filter($where)->each(static fn (Crawler $picture): string => (string) $picture->attr('style'));
        $this->addToCollection(self::OUT_1, $boxId);

        self::assertCount(0, $pictures(self::COLLECTION_PAGE, '.collection-box-photo'), 'no photo yet');
        $this->database->executeStatement("UPDATE puzzle_box SET image = 'thewholebox.png'");
        self::assertStringContainsString('thewholebox', implode(' ', $pictures(self::COLLECTION_PAGE, '.collection-box-photo')));
        self::assertStringContainsString('thewholebox', implode(' ', $pictures('/en/wishlist/' . self::OUT_1 . '/add', '.box-choice-picture')));

        // The photo shows them all, the hidden one too
        $this->database->executeStatement("UPDATE puzzle SET hide_image_until = '2099-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_4000]);
        foreach ([self::COLLECTION_PAGE, '/en/wishlist/' . self::OUT_1 . '/add'] as $url) {
            $this->browser->request('GET', $url);
            self::assertStringNotContainsString('thewholebox', (string) $this->browser->getResponse()->getContent(), $url);
        }
    }

    public function testWhatMakesABoxFull(): void
    {
        $query = self::getContainer()->get(GetPuzzleBoxes::class);
        $small = PuzzleBoxSeeding::box($this->messageBus, [self::IN_1, self::IN_2], 'Small');
        $big = PuzzleBoxSeeding::box($this->messageBus, [self::IN_1, self::IN_2, self::IN_3], 'Big');
        $secret = PuzzleBoxSeeding::box($this->messageBus, [self::OUT_1, self::OUT_2, PuzzleFixture::PUZZLE_4000], 'Secret');
        $full = static fn (array $ids): array => array_map(static fn (PuzzleBoxView $box): string => $box->boxId, $query->fullAmong($ids));

        self::assertSame([], $full([]));
        self::assertSame([], $full([self::IN_1]));
        self::assertSame([$small], $full([self::IN_1, self::IN_2]));
        // A puzzle stands behind one card only: the bigger box
        self::assertSame([$big], $full([self::IN_1, self::IN_2, self::IN_3]));
        self::assertSame([], $full([self::OUT_1, self::OUT_2]));

        // One is secret: it is not missed, and nothing tells that it is there
        $this->database->executeStatement("UPDATE puzzle SET hide_until = " . TestClock::SQL_NOW . " + INTERVAL '1 day' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_4000]);
        self::assertSame([$secret], $full([self::OUT_1, self::OUT_2, PuzzleFixture::PUZZLE_4000]));
        self::assertSame(2, $query->fullAmong([self::OUT_1, self::OUT_2])[0]->count());
    }

    private function addToCollection(string $puzzleId, string $boxId, string $collectionId = self::COLLECTION, string $context = 'detail', string $openCollectionId = ''): string
    {
        $this->browser->request('POST', '/en/collections/' . $puzzleId . '/add', [
            'context' => $context,
            'collection_id' => $openCollectionId,
            'box' => $boxId,
            'collection_puzzle_action_form' => ['collection' => $collectionId, 'collectionVisibility' => 'private'],
        ], server: ['HTTP_TURBO_FRAME' => 'modal-frame'] + self::STREAM);
        self::assertResponseIsSuccessful();

        return html_entity_decode((string) $this->browser->getResponse()->getContent());
    }

    private function itemsOf(string $puzzleId): int
    {
        $count = $this->database->fetchOne('SELECT count(*) FROM collection_item WHERE player_id = :player AND collection_id = :collection AND puzzle_id = :puzzle', [
            'player' => self::PLAYER, 'collection' => self::COLLECTION, 'puzzle' => $puzzleId,
        ]);
        self::assertIsInt($count);

        return $count;
    }
}
