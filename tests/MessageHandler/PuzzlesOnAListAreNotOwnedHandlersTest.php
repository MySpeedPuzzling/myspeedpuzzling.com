<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CollectionCanNotBeDefault;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Message\ChangeDefaultCollection;
use SpeedPuzzling\Web\Message\CopyPuzzlesToCollection;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Message\MovePuzzlesToCollection;
use SpeedPuzzling\Web\Message\MovePuzzleToCollection;
use SpeedPuzzling\Web\Message\RemovePuzzlesFromAllCollections;
use SpeedPuzzling\Web\Results\PreviouslyOwned\SaleAtHome;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Value\CollectionType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * What changes "the puzzles I own" leaves a list alone (docs/features/collections/types-and-look.md "Owned - one rule").
 * Fixtures, all PLAYER_WITH_STRIPE's: PUZZLE_500_02 is in the main collection, COLLECTION_PUBLIC and
 * COLLECTION_STRIPE_TREFL and listed as SELLSWAP_02; PUZZLE_3000 and PUZZLE_9000 are wishes in no collection.
 */
final class PuzzlesOnAListAreNotOwnedHandlersTest extends KernelTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string OWN = CollectionFixture::COLLECTION_PUBLIC;
    private const string LIST = CollectionFixture::COLLECTION_STRIPE_TREFL;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->changeType(self::LIST, CollectionType::List);
        // "Remove it from the wishlist when I get it" - some fixtures have it off
        $this->database->executeStatement('UPDATE wish_list_item SET remove_on_collection_add = true WHERE player_id = :player', ['player' => self::PLAYER]);
    }

    public function testTheLastOwnCopySoldStaysOnTheList(): void
    {
        $envelope = $this->messageBus->dispatch(new MarkPuzzleAsSoldOrSwapped(SellSwapListItemFixture::SELLSWAP_02, self::PLAYER, buyerInput: null));

        $atHome = $envelope->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(SaleAtHome::class, $atHome);
        self::assertSame(SaleAtHome::REMOVED, $atHome->outcome);
        self::assertSame([self::LIST], $this->collectionsOf(PuzzleFixture::PUZZLE_500_02));
    }

    public function testRemovingFromAllCollectionsLeavesTheList(): void
    {
        // PUZZLE_1000_04 is on the list only
        $this->messageBus->dispatch(new RemovePuzzlesFromAllCollections(self::PLAYER, [PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_04]));

        self::assertSame([self::LIST], $this->collectionsOf(PuzzleFixture::PUZZLE_500_02));
        self::assertSame([self::LIST], $this->collectionsOf(PuzzleFixture::PUZZLE_1000_04));
    }

    public function testAWishIsFulfilledOnlyByACollectionOfOwnPuzzles(): void
    {
        $wishes = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_3000, PuzzleFixture::PUZZLE_9000];
        self::assertSame($wishes, $this->wishes());

        $this->messageBus->dispatch(new AddPuzzleToCollection(self::PLAYER, PuzzleFixture::PUZZLE_3000, self::LIST, null));
        $this->messageBus->dispatch(new AddPuzzleToCollection(self::PLAYER, PuzzleFixture::PUZZLE_9000, self::LIST, null));
        self::assertSame($wishes, $this->wishes(), 'On a list they are still wishes');

        // Copied among the own ones, moved there one by one or with others: the player got the puzzle
        $this->messageBus->dispatch(new CopyPuzzlesToCollection(self::PLAYER, [PuzzleFixture::PUZZLE_3000], self::LIST, self::OWN));
        self::assertSame([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_9000], $this->wishes());

        $this->messageBus->dispatch(new MovePuzzlesToCollection(self::PLAYER, [PuzzleFixture::PUZZLE_9000], self::LIST, null));
        self::assertSame([PuzzleFixture::PUZZLE_500_01], $this->wishes());
        self::assertSame([null], $this->collectionsOf(PuzzleFixture::PUZZLE_9000));
    }

    public function testASingleMoveFromAListFulfilsTheWishAndOneBetweenOwnCollectionsTouchesNone(): void
    {
        $this->messageBus->dispatch(new AddPuzzleToCollection(self::PLAYER, PuzzleFixture::PUZZLE_3000, self::LIST, null));
        $this->messageBus->dispatch(new MovePuzzleToCollection(self::PLAYER, PuzzleFixture::PUZZLE_3000, self::LIST, self::OWN, null));
        self::assertNotContains(PuzzleFixture::PUZZLE_3000, $this->wishes());

        // PUZZLE_500_01 is in COLLECTION_PUBLIC and wished at once (fixtures): moving an own puzzle is not getting it
        $this->messageBus->dispatch(new MovePuzzleToCollection(self::PLAYER, PuzzleFixture::PUZZLE_500_01, self::OWN, null, null));
        self::assertContains(PuzzleFixture::PUZZLE_500_01, $this->wishes());
    }

    public function testAListIsNeverTheDefaultCollection(): void
    {
        $this->messageBus->dispatch(new ChangeDefaultCollection(self::PLAYER, self::OWN));
        $this->changeType(self::OWN, CollectionType::Practice);
        self::assertNull($this->defaultCollection(), 'A default that becomes a list falls back to the main collection');

        $player = self::getContainer()->get(EntityManagerInterface::class)->find(Player::class, self::PLAYER);
        self::assertNotNull($player);
        $this->expectException(CollectionCanNotBeDefault::class);
        $player->changeDefaultCollection($this->collection(self::LIST));
    }

    private function changeType(string $collectionId, CollectionType $type): void
    {
        $this->collection($collectionId)->changeType($type);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    private function collection(string $collectionId): Collection
    {
        $collection = self::getContainer()->get(EntityManagerInterface::class)->find(Collection::class, $collectionId);
        self::assertNotNull($collection);

        return $collection;
    }

    private function defaultCollection(): mixed
    {
        return $this->database->fetchOne('SELECT default_collection_id FROM player WHERE id = :player', ['player' => self::PLAYER]);
    }

    /**
     * @return list<mixed>
     */
    private function wishes(): array
    {
        return $this->database->fetchFirstColumn('SELECT puzzle_id FROM wish_list_item WHERE player_id = :player ORDER BY puzzle_id', ['player' => self::PLAYER]);
    }

    /**
     * @return list<mixed>
     */
    private function collectionsOf(string $puzzleId): array
    {
        return $this->database->fetchFirstColumn(
            'SELECT collection_id FROM collection_item WHERE player_id = :player AND puzzle_id = :puzzle ORDER BY collection_id',
            ['player' => self::PLAYER, 'puzzle' => $puzzleId],
        );
    }
}
