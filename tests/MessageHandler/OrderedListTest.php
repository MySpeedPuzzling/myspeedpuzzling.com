<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\NotPossibleOnThisList;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Message\ChangeCollectionItemCopies;
use SpeedPuzzling\Web\Message\MarkCollectionItemDone;
use SpeedPuzzling\Web\Message\MovePuzzlesToCollection;
use SpeedPuzzling\Web\Message\ReceiveOrderedPuzzle;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A puzzle on an Ordered list is finished once the player has it: "It arrived", or any other way into a collection of
 * their own puzzles (docs/features/collections/types-and-look.md "Done (To do, Ordered, Wishlist)"). COLLECTION_STRIPE_TREFL of
 * PLAYER_WITH_STRIPE is the Ordered list: ITEM_17 = PUZZLE_1000_04, in no other collection; ITEM_30 = PUZZLE_1000_05,
 * also in COLLECTION_PUBLIC.
 */
final class OrderedListTest extends KernelTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LIST = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string OWN = CollectionFixture::COLLECTION_PUBLIC;
    private const string ITEM = CollectionItemFixture::ITEM_17;
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_04;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->update('collection', ['type' => 'ordered'], ['id' => self::LIST]);
    }

    public function testAnArrivedPuzzleGoesIntoTheChosenCollectionAndOffTheWishlist(): void
    {
        $this->messageBus->dispatch(new AddPuzzleToCollection(self::PLAYER, PuzzleFixture::PUZZLE_3000, self::LIST, null));
        $this->database->executeStatement('UPDATE wish_list_item SET remove_on_collection_add = true WHERE player_id = :player', ['player' => self::PLAYER]);
        $item = $this->database->fetchOne('SELECT id FROM collection_item WHERE collection_id = :list AND puzzle_id = :puzzle', ['list' => self::LIST, 'puzzle' => PuzzleFixture::PUZZLE_3000]);
        self::assertIsString($item);

        $this->messageBus->dispatch(new ReceiveOrderedPuzzle($item, self::PLAYER, self::OWN));

        self::assertTrue($this->isDone($item));
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM collection_item WHERE collection_id = :own AND puzzle_id = :puzzle', ['own' => self::OWN, 'puzzle' => PuzzleFixture::PUZZLE_3000]));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM wish_list_item WHERE player_id = :player AND puzzle_id = :puzzle', ['player' => self::PLAYER, 'puzzle' => PuzzleFixture::PUZZLE_3000]));
    }

    public function testASecondCopyArrivesWhereThePuzzleAlreadyIs(): void
    {
        $this->messageBus->dispatch(new ReceiveOrderedPuzzle(CollectionItemFixture::ITEM_30, self::PLAYER, self::OWN));

        self::assertTrue($this->isDone(CollectionItemFixture::ITEM_30));
    }

    /**
     * A wished puzzle is waited for just the same - there it is the only way
     */
    #[TestWith(['ordered'])]
    #[TestWith(['wishlist'])]
    public function testGettingThePuzzleAnyOtherWayFinishesItToo(string $type): void
    {
        $this->database->update('collection', ['type' => $type], ['id' => self::LIST]);

        // On another list it is still on its way
        $this->database->insert('collection', ['id' => '018d0000-0000-7000-8000-00000000aaaa', 'player_id' => self::PLAYER, 'name' => 'Just a list', 'visibility' => 'private', 'type' => 'list', 'created_at' => '2026-01-01 00:00:00']);
        $this->messageBus->dispatch(new AddPuzzleToCollection(self::PLAYER, self::PUZZLE, '018d0000-0000-7000-8000-00000000aaaa', null));
        self::assertFalse($this->isDone(self::ITEM));

        // Moved from there among the player's own ones
        $this->messageBus->dispatch(new MovePuzzlesToCollection(self::PLAYER, [self::PUZZLE], '018d0000-0000-7000-8000-00000000aaaa', null));
        self::assertTrue($this->isDone(self::ITEM));
    }

    public function testItArrivesOnlyAmongThePlayersOwnPuzzles(): void
    {
        $this->assertRefused(CollectionItemNotFound::class, new ReceiveOrderedPuzzle(self::ITEM, PlayerFixture::PLAYER_REGULAR, null));
        $this->assertRefused(CollectionItemNotFound::class, new MarkCollectionItemDone(self::ITEM, PlayerFixture::PLAYER_REGULAR));
        $this->assertRefused(CollectionNotFound::class, new ReceiveOrderedPuzzle(self::ITEM, self::PLAYER, CollectionFixture::COLLECTION_FAVORITES));
        $this->assertRefused(NotPossibleOnThisList::class, new ReceiveOrderedPuzzle(self::ITEM, self::PLAYER, self::LIST));
        // A page left open while the list became something else
        $this->database->update('collection', ['type' => 'list'], ['id' => self::LIST]);
        $this->assertRefused(NotPossibleOnThisList::class, new ReceiveOrderedPuzzle(self::ITEM, self::PLAYER, null));
        $this->assertRefused(NotPossibleOnThisList::class, new MarkCollectionItemDone(self::ITEM, self::PLAYER));

        self::assertFalse($this->isDone(self::ITEM));
    }

    public function testCopiesAreOfOwnPuzzlesAndWhatAnItemHoldsIsKept(): void
    {
        $this->database->update('collection_item', ['copies' => 3], ['id' => self::ITEM]);

        $this->assertRefused(NotPossibleOnThisList::class, new ChangeCollectionItemCopies(self::ITEM, self::PLAYER, 2));
        self::assertSame(3, $this->database->fetchOne('SELECT copies FROM collection_item WHERE id = :id', ['id' => self::ITEM]));
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    private function assertRefused(string $expected, object $message): void
    {
        // As a new request: the collection's type is read again
        self::getContainer()->get('doctrine')->getManager()->clear();

        try {
            $this->messageBus->dispatch($message);
            self::fail($message::class . ' was not refused');
        } catch (HandlerFailedException | HttpException $exception) {
            // One with its own HTTP status comes as it is (UnwrapHttpExceptionMiddleware)
            self::assertInstanceOf($expected, $exception instanceof HandlerFailedException ? $exception->getPrevious() : $exception);
        }
    }

    private function isDone(string $itemId): mixed
    {
        return $this->database->fetchOne('SELECT done_at IS NOT NULL FROM collection_item WHERE id = :id', ['id' => $itemId]);
    }
}
