<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\PreviouslyOwned;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Message\MarkPuzzlesAsSoldOrSwapped;
use SpeedPuzzling\Web\Results\PreviouslyOwned\SaleAtHome;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Value\CustomValues;
use SpeedPuzzling\Web\Value\HowPuzzleLeft;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * What a sale does to the seller's collections (docs/features/collections/home-collection/README.md "Selling and
 * swapping"): one copy less and an entry with a copy of the item, or the last copy into "Previously owned" (values
 * joined, photos re-pointed, collection names), or kept.
 *
 * Fixtures: PLAYER_WITH_STRIPE has PUZZLE_500_02 three times - ITEM_23 (main collection, 2026-10-13), ITEM_02
 * ("My Ravensburger Collection", 2026-07-26), ITEM_18 ("My Trefl Collection", 2026-08-15) - listed as SELLSWAP_02 (swap);
 * PUZZLE_500_01 once (ITEM_01, with a comment, also on their wishlist) listed as SELLSWAP_01 (sell); PUZZLE_1000_01
 * (ITEM_03) listed as SELLSWAP_03 (sell or swap).
 */
final class SoldCopiesLeaveHomeTest extends KernelTestCase
{
    private const string SELLER = PlayerFixture::PLAYER_WITH_STRIPE;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->database = $container->get(Connection::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
    }

    public function testTheLastCopyLeavesWithEverythingItHadInOneEntry(): void
    {
        $this->changeItem(CollectionItemFixture::ITEM_23, values: ['field-a' => 'from main']);
        $this->changeItem(CollectionItemFixture::ITEM_02, comment: 'Kept in the attic', values: ['field-a' => 'from Ravensburger', 'field-b' => 4]);
        $this->changeItem(CollectionItemFixture::ITEM_18, comment: 'Second comment', values: ['field-c' => ['x', 'y']]);

        $shared = CopyPhotoLimits::directoryOf(self::SELLER) . 'shared.jpg';
        $this->addPhoto(CollectionItemFixture::ITEM_02, 'ravensburger-1.jpg', 0);
        $this->addPhoto(CollectionItemFixture::ITEM_02, 'shared.jpg', 1);
        $this->addPhoto(CollectionItemFixture::ITEM_18, 'trefl-1.jpg', 0);
        // A copied item has its own row on the same object - it moves once
        $this->addPhoto(CollectionItemFixture::ITEM_23, 'shared.jpg', 0);

        $atHome = $this->sell(SellSwapListItemFixture::SELLSWAP_02);

        self::assertSame(SaleAtHome::REMOVED, $atHome->outcome);
        self::assertSame(0, $this->itemsOf(PuzzleFixture::PUZZLE_500_02));

        $entry = $this->onlyEntryOf(PuzzleFixture::PUZZLE_500_02);
        self::assertSame(HowPuzzleLeft::Swapped->value, $entry['how'], 'A swap listing');
        self::assertSame(1, $entry['copies']);
        self::assertSame('Kept in the attic', $entry['comment'], 'The first comment there is (main collection first, then the oldest)');
        self::assertSame([Collection::SYSTEM_ID, 'My Ravensburger Collection', 'My Trefl Collection'], $this->namesOf($entry));
        self::assertSame('2026-07-26 12:00:00', $entry['owned_since'], 'The oldest added date');
        self::assertNotNull($entry['sold_swapped_item_id']);
        self::assertSame(
            ['field-a' => 'from main', 'field-b' => 4, 'field-c' => ['x', 'y']],
            CustomValues::fromStored($entry['custom_values'])->values,
            'Joined: an earlier item wins, a later one fills the gaps',
        );

        $photos = $this->database->fetchAllAssociative(
            'SELECT path, position, collection_item_id FROM copy_photo WHERE previously_owned_puzzle_id = :id ORDER BY position',
            ['id' => $entry['id']],
        );
        self::assertSame([$shared, $this->photoPath('ravensburger-1.jpg'), $this->photoPath('trefl-1.jpg')], array_column($photos, 'path'), 'Main collection first, one row per object');
        self::assertSame([0, 1, 2], array_column($photos, 'position'));
        self::assertSame([null, null, null], array_column($photos, 'collection_item_id'));
        self::assertSame(3, $this->database->fetchOne('SELECT COUNT(*) FROM copy_photo WHERE player_id = :player', ['player' => self::SELLER]), 'The duplicate row went with its item');
    }

    public function testTheLastCopyTakesTheWishlistEntryWithIt(): void
    {
        self::assertSame(1, $this->wished(PuzzleFixture::PUZZLE_500_01));

        $atHome = $this->sell(SellSwapListItemFixture::SELLSWAP_01);

        self::assertSame(SaleAtHome::REMOVED, $atHome->outcome);
        self::assertSame(0, $this->wished(PuzzleFixture::PUZZLE_500_01));
        $entry = $this->onlyEntryOf(PuzzleFixture::PUZZLE_500_01);
        self::assertSame(HowPuzzleLeft::Sold->value, $entry['how']);
        self::assertSame('Beautiful landscape puzzle, one of my favorites!', $entry['comment']);
        self::assertSame(['My Ravensburger Collection'], $this->namesOf($entry));
    }

    public function testSwitchedOffTheLastCopyStaysAndNothingIsKeptAside(): void
    {
        $salesBefore = $this->salesOf(PuzzleFixture::PUZZLE_500_01);
        $atHome = $this->sell(SellSwapListItemFixture::SELLSWAP_01, keepInCollection: true);

        self::assertSame(SaleAtHome::KEPT, $atHome->outcome);
        self::assertTrue($atHome->puzzleStays());
        self::assertSame(1, $this->itemsOf(PuzzleFixture::PUZZLE_500_01));
        self::assertSame(1, $this->wished(PuzzleFixture::PUZZLE_500_01), 'The wishlist is left alone too');
        self::assertSame(0, $this->entriesOf(PuzzleFixture::PUZZLE_500_01));
        self::assertSame($salesBefore + 1, $this->salesOf(PuzzleFixture::PUZZLE_500_01), 'The sale is recorded');
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item WHERE id = :id', ['id' => SellSwapListItemFixture::SELLSWAP_01]), 'The listing goes');
    }

    public function testTwoCopiesLeaveOneAndAnEntryWithACopyOfTheItem(): void
    {
        $this->changeItem(CollectionItemFixture::ITEM_02, copies: 2, comment: 'Two boxes', values: ['field-a' => 'mine']);
        $this->addPhoto(CollectionItemFixture::ITEM_02, 'stays.jpg', 0);

        $atHome = $this->sell(SellSwapListItemFixture::SELLSWAP_02);

        self::assertSame(SaleAtHome::ONE_COPY_LESS, $atHome->outcome);
        self::assertSame(1, $atHome->copiesLeft);
        self::assertSame(1, $this->copiesOf(CollectionItemFixture::ITEM_02));
        self::assertSame(1, $this->copiesOf(CollectionItemFixture::ITEM_23), 'Items below the largest number are not touched');
        self::assertSame(1, $this->copiesOf(CollectionItemFixture::ITEM_18));

        $entry = $this->onlyEntryOf(PuzzleFixture::PUZZLE_500_02);
        self::assertSame('Two boxes', $entry['comment']);
        self::assertSame(['field-a' => 'mine'], CustomValues::fromStored($entry['custom_values'])->values);
        self::assertSame(['My Ravensburger Collection'], $this->namesOf($entry));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM copy_photo WHERE previously_owned_puzzle_id = :id', ['id' => $entry['id']]), 'The photos stay with the copies at home');
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM copy_photo WHERE collection_item_id = :id', ['id' => CollectionItemFixture::ITEM_02]));

        // The item's values are its own still - the entry has a copy
        self::assertSame(['field-a' => 'mine'], CustomValues::fromStored($this->database->fetchOne('SELECT custom_values FROM collection_item WHERE id = :id', ['id' => CollectionItemFixture::ITEM_02]))->values);
    }

    public function testThreeCopiesInTwoItemsLeaveTwoInEachAndTheEntryComesFromTheMainCollection(): void
    {
        $this->changeItem(CollectionItemFixture::ITEM_23, copies: 3, comment: 'Main box');
        $this->changeItem(CollectionItemFixture::ITEM_02, copies: 3, comment: 'Ravensburger box');

        $atHome = $this->sell(SellSwapListItemFixture::SELLSWAP_02, keepInCollection: true);

        self::assertSame(SaleAtHome::ONE_COPY_LESS, $atHome->outcome, 'The switch is about the last copy only');
        self::assertSame(2, $atHome->copiesLeft);
        self::assertSame(2, $this->copiesOf(CollectionItemFixture::ITEM_23));
        self::assertSame(2, $this->copiesOf(CollectionItemFixture::ITEM_02));
        self::assertSame(1, $this->copiesOf(CollectionItemFixture::ITEM_18));

        $entry = $this->onlyEntryOf(PuzzleFixture::PUZZLE_500_02);
        self::assertSame('Main box', $entry['comment']);
        self::assertSame([Collection::SYSTEM_ID, 'My Ravensburger Collection'], $this->namesOf($entry));
        self::assertSame('2026-07-26 12:00:00', $entry['owned_since']);
    }

    public function testASellOrSwapListingRecordsWhatTheSellerChose(): void
    {
        $this->sell(SellSwapListItemFixture::SELLSWAP_03, howForBoth: HowPuzzleLeft::Swapped);

        self::assertSame(HowPuzzleLeft::Swapped->value, $this->onlyEntryOf(PuzzleFixture::PUZZLE_1000_01)['how']);
    }

    public function testASellerWhoDoesNotOwnThePuzzleGetsNoEntry(): void
    {
        $this->database->executeStatement('DELETE FROM collection_item WHERE player_id = :seller AND puzzle_id = :puzzle', ['seller' => self::SELLER, 'puzzle' => PuzzleFixture::PUZZLE_500_02]);

        $atHome = $this->sell(SellSwapListItemFixture::SELLSWAP_02);

        self::assertSame(SaleAtHome::NOT_OWNED, $atHome->outcome);
        self::assertSame(0, $this->entriesOf(PuzzleFixture::PUZZLE_500_02));
    }

    public function testTheBulkActionTakesTheDefaultsPerPuzzle(): void
    {
        $this->changeItem(CollectionItemFixture::ITEM_02, copies: 2);

        $this->messageBus->dispatch(new MarkPuzzlesAsSoldOrSwapped(self::SELLER, [PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_1000_01]));

        // Two copies: one stays
        self::assertSame(1, $this->copiesOf(CollectionItemFixture::ITEM_02));
        self::assertSame(3, $this->itemsOf(PuzzleFixture::PUZZLE_500_02));
        self::assertSame(HowPuzzleLeft::Swapped->value, $this->onlyEntryOf(PuzzleFixture::PUZZLE_500_02)['how']);
        // The last copy: removed, into Previously owned
        self::assertSame(0, $this->itemsOf(PuzzleFixture::PUZZLE_500_01));
        self::assertSame(HowPuzzleLeft::Sold->value, $this->onlyEntryOf(PuzzleFixture::PUZZLE_500_01)['how']);
        // A sell-or-swap listing: sold
        self::assertSame(HowPuzzleLeft::Sold->value, $this->onlyEntryOf(PuzzleFixture::PUZZLE_1000_01)['how']);
    }

    public function testARolledBackSaleChangesNothingAtHome(): void
    {
        $this->addPhoto(CollectionItemFixture::ITEM_01, 'kept.jpg', 0);

        try {
            // Somebody else's listing: refused before anything is written
            $this->messageBus->dispatch(new MarkPuzzleAsSoldOrSwapped(SellSwapListItemFixture::SELLSWAP_01, PlayerFixture::PLAYER_REGULAR, null));
            self::fail('Refused');
        } catch (\Throwable) {
        }

        self::assertSame(1, $this->itemsOf(PuzzleFixture::PUZZLE_500_01));
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM copy_photo WHERE collection_item_id = :id', ['id' => CollectionItemFixture::ITEM_01]));
        self::assertSame(0, $this->entriesOf(PuzzleFixture::PUZZLE_500_01));
    }

    private function sell(string $listingId, bool $keepInCollection = false, null|HowPuzzleLeft $howForBoth = null): SaleAtHome
    {
        $envelope = $this->messageBus->dispatch(new MarkPuzzleAsSoldOrSwapped(
            sellSwapListItemId: $listingId,
            playerId: self::SELLER,
            buyerInput: null,
            keepInCollection: $keepInCollection,
            howForBoth: $howForBoth,
        ));
        $this->entityManager->clear();

        $atHome = $envelope->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(SaleAtHome::class, $atHome);

        return $atHome;
    }

    /**
     * @param null|array<string, string|int|float|bool|list<string>> $values
     */
    private function changeItem(string $itemId, null|int $copies = null, null|string $comment = null, null|array $values = null): void
    {
        $item = $this->entityManager->find(CollectionItem::class, $itemId);
        self::assertNotNull($item);

        if ($copies !== null) {
            $item->changeCopies($copies);
        }

        if ($comment !== null) {
            $item->changeComment($comment);
        }

        if ($values !== null) {
            $item->changeCustomValues(new CustomValues($values));
        }

        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    private function addPhoto(string $itemId, string $name, int $position): void
    {
        $item = $this->entityManager->find(CollectionItem::class, $itemId);
        self::assertNotNull($item);
        $path = $this->photoPath($name);
        $this->entityManager->persist(new CopyPhoto(Uuid::uuid7(), $item, $path, substr($path, 0, -4) . '-thumb.jpg', $position, null, null, TestClock::now()));
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    private function photoPath(string $name): string
    {
        return CopyPhotoLimits::directoryOf(self::SELLER) . $name;
    }

    private function itemsOf(string $puzzleId): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM collection_item WHERE player_id = :seller AND puzzle_id = :puzzle', ['seller' => self::SELLER, 'puzzle' => $puzzleId]);
        assert(is_int($count));

        return $count;
    }

    private function copiesOf(string $itemId): int
    {
        $copies = $this->database->fetchOne('SELECT copies FROM collection_item WHERE id = :id', ['id' => $itemId]);
        assert(is_int($copies));

        return $copies;
    }

    private function salesOf(string $puzzleId): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM sold_swapped_item WHERE seller_id = :seller AND puzzle_id = :puzzle', ['seller' => self::SELLER, 'puzzle' => $puzzleId]);
        assert(is_int($count));

        return $count;
    }

    private function wished(string $puzzleId): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM wish_list_item WHERE player_id = :seller AND puzzle_id = :puzzle', ['seller' => self::SELLER, 'puzzle' => $puzzleId]);
        assert(is_int($count));

        return $count;
    }

    private function entriesOf(string $puzzleId): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM previously_owned_puzzle WHERE player_id = :seller AND puzzle_id = :puzzle', ['seller' => self::SELLER, 'puzzle' => $puzzleId]);
        assert(is_int($count));

        return $count;
    }

    /**
     * @param array<string, mixed> $entry
     * @return mixed
     */
    private function namesOf(array $entry): mixed
    {
        self::assertIsString($entry['collection_names']);

        return json_decode($entry['collection_names'], true);
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyEntryOf(string $puzzleId): array
    {
        $rows = $this->database->fetchAllAssociative('SELECT * FROM previously_owned_puzzle WHERE player_id = :seller AND puzzle_id = :puzzle', ['seller' => self::SELLER, 'puzzle' => $puzzleId]);
        self::assertCount(1, $rows);

        return $rows[0];
    }
}
