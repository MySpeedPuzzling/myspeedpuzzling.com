<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Entity\ListingPhoto;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PreviouslyOwnedPuzzle;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Exceptions\InvalidCopies;
use SpeedPuzzling\Web\Exceptions\InvalidCopyPhotoCaption;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\CopyPuzzlesToCollection;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\MovePuzzlesToCollection;
use SpeedPuzzling\Web\Message\MovePuzzleToCollection;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Query\GetStoredFileReferences;
use SpeedPuzzling\Web\Query\IsPuzzleInUse;
use SpeedPuzzling\Web\Services\CollectionItemRows;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Value\HowPuzzleLeft;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The rows of the home collection's foundation (docs/features/collections/home-collection/implementation-plan.md "F"):
 * a collection item's number of copies and the photos of the copy through copy, move, two items becoming one and a
 * puzzle merge (CollectionItemRows), "Previously owned" through a merge and its revert, and account deletion.
 *
 * Fixtures: PLAYER_WITH_STRIPE owns COLLECTION_PUBLIC (500_01, 500_02, 500_04, 500_05, 1000_01, 1000_03, 1000_05,
 * 300) and COLLECTION_STRIPE_TREFL (1000_04, 500_02, 1000_05).
 */
final class CollectionItemCopiesAndPhotosTest extends KernelTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string SOURCE = CollectionFixture::COLLECTION_PUBLIC;
    private const string TARGET = CollectionFixture::COLLECTION_STRIPE_TREFL;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testCopiesAreOneToNinetyNine(): void
    {
        $item = $this->item(CollectionItemFixture::ITEM_01);
        self::assertSame(1, $item->copies, 'Every item starts with one copy');

        $item->changeCopies(CollectionItem::MAX_COPIES);
        self::assertSame(99, $item->copies);

        foreach ([0, -1, 100] as $refused) {
            try {
                $item->changeCopies($refused);
                self::fail("$refused copies must be refused");
            } catch (InvalidCopies) {
                self::assertSame(99, $item->copies, 'A refused number changes nothing');
            }
        }

        $this->entityManager->flush();
        self::assertSame(99, $this->number('SELECT copies FROM collection_item WHERE id = :id', ['id' => CollectionItemFixture::ITEM_01]));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM collection_item WHERE copies <> 1 AND id <> :id', ['id' => CollectionItemFixture::ITEM_01]), 'The column defaults to 1');
    }

    public function testACopyTakesTheNumberOfCopiesAndNewPhotoRowsOnTheSameObjects(): void
    {
        $source = CollectionItemFixture::ITEM_01;
        $this->setCopies($source, 3);
        $this->addPhotos($source, 2, 'box');

        $this->messageBus->dispatch(new CopyPuzzlesToCollection(self::OWNER, [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_04], self::SOURCE, self::TARGET));
        $this->entityManager->clear();

        $copy = $this->itemId(PuzzleFixture::PUZZLE_500_01, self::TARGET);
        self::assertNotSame($source, $copy);
        self::assertSame(3, $this->copiesOf($copy));
        self::assertSame(3, $this->copiesOf($source), 'The source keeps its own');

        $sourcePhotos = $this->photosOf($source);
        $copyPhotos = $this->photosOf($copy);
        self::assertSame(['box-0', 'box-1'], array_column($sourcePhotos, 'label'));
        self::assertSame(
            array_map(static fn (array $photo): array => [$photo['path'], $photo['thumbnail_path'], $photo['position'], $photo['caption']], $sourcePhotos),
            array_map(static fn (array $photo): array => [$photo['path'], $photo['thumbnail_path'], $photo['position'], $photo['caption']], $copyPhotos),
            'The copy has its own rows on the same objects, in the same order with the same captions',
        );
        self::assertNotSame(array_column($sourcePhotos, 'id'), array_column($copyPhotos, 'id'));

        // An item without photos and with one copy is copied as it is
        $plainCopy = $this->itemId(PuzzleFixture::PUZZLE_500_04, self::TARGET);
        self::assertSame(1, $this->copiesOf($plainCopy));
        self::assertSame([], $this->photosOf($plainCopy));

        // Both rows reference the objects: the clean-up keeps them while either is there
        $references = self::getContainer()->get(GetStoredFileReferences::class)->referencedAmong([$sourcePhotos[0]['path'], $sourcePhotos[0]['thumbnail_path']]);
        self::assertCount(2, $references);
    }

    public function testTwoItemsBecomingOneOnAMoveKeepTheLargerNumberAndEveryPhoto(): void
    {
        // 500_02 is in both collections: the leaving item has more copies and photos than the staying one
        $leaving = $this->itemId(PuzzleFixture::PUZZLE_500_02, self::SOURCE);
        $staying = $this->itemId(PuzzleFixture::PUZZLE_500_02, self::TARGET);
        $this->setCopies($leaving, 4);
        $this->setCopies($staying, 2);
        $this->addPhotos($staying, 3, 'staying');
        $this->addPhotos($leaving, 5, 'leaving');
        // 1000_05 too: the staying one has more - never the sum
        self::assertNotNull($this->findItemId(PuzzleFixture::PUZZLE_1000_05, self::SOURCE));
        $stayingMore = $this->itemId(PuzzleFixture::PUZZLE_1000_05, self::TARGET);
        $this->setCopies($stayingMore, 3);
        // 500_01 is only in the source: it moves with everything on it
        $moved = CollectionItemFixture::ITEM_01;
        $this->setCopies($moved, 2);
        $this->addPhotos($moved, 1, 'moved');

        $this->messageBus->dispatch(new MovePuzzlesToCollection(self::OWNER, [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_05], self::SOURCE, self::TARGET));
        $this->entityManager->clear();

        self::assertNull($this->findItemId(PuzzleFixture::PUZZLE_500_02, self::SOURCE));
        self::assertSame(4, $this->copiesOf($staying));
        // Every photo of both, the staying item's first, then the leaving item's in their order - 8, over the cap of
        // adding: a move never deletes a photo
        self::assertSame(
            ['staying-0', 'staying-1', 'staying-2', 'leaving-0', 'leaving-1', 'leaving-2', 'leaving-3', 'leaving-4'],
            array_column($this->photosOf($staying), 'label'),
        );
        self::assertGreaterThan(CopyPhotoLimits::MAX_PER_ITEM, count($this->photosOf($staying)));
        self::assertSame(range(0, 7), array_column($this->photosOf($staying), 'position'));

        self::assertNull($this->findItemId(PuzzleFixture::PUZZLE_1000_05, self::SOURCE));
        self::assertSame(3, $this->copiesOf($stayingMore));

        self::assertSame($moved, $this->itemId(PuzzleFixture::PUZZLE_500_01, self::TARGET));
        self::assertSame(2, $this->copiesOf($moved));
        self::assertSame(['moved-0'], array_column($this->photosOf($moved), 'label'));

        self::assertSame(9, $this->number('SELECT COUNT(*) FROM copy_photo'), 'No photo was lost on the way');
    }

    public function testTheSingleMoveDoesTheSame(): void
    {
        $leaving = $this->itemId(PuzzleFixture::PUZZLE_500_02, self::SOURCE);
        $staying = $this->itemId(PuzzleFixture::PUZZLE_500_02, self::TARGET);
        $this->setCopies($leaving, 5);
        $this->addPhotos($leaving, 2, 'leaving');
        $this->addPhotos($staying, 1, 'staying');

        $this->messageBus->dispatch(new MovePuzzleToCollection(self::OWNER, PuzzleFixture::PUZZLE_500_02, self::SOURCE, self::TARGET, null));
        $this->entityManager->clear();

        self::assertNull($this->findItemId(PuzzleFixture::PUZZLE_500_02, self::SOURCE));
        self::assertSame(5, $this->copiesOf($staying));
        self::assertSame(['staying-0', 'leaving-0', 'leaving-1'], array_column($this->photosOf($staying), 'label'));
    }

    /**
     * A merge of several puzzles meets the survivor's item more than once in one unit of work: the photos moved onto
     * it by the first call are not written yet when the second comes - they still count for the order.
     */
    public function testBecomingOneTwiceInOneUnitOfWorkAppendsAfterWhatIsNotWrittenYet(): void
    {
        $staying = CollectionItemFixture::ITEM_01;
        $first = $this->itemId(PuzzleFixture::PUZZLE_1000_01, self::SOURCE);
        $second = $this->itemId(PuzzleFixture::PUZZLE_1000_04, self::TARGET);
        $this->addPhotos($staying, 1, 'staying');
        $this->addPhotos($first, 2, 'first');
        $this->addPhotos($second, 2, 'second');

        $rows = self::getContainer()->get(CollectionItemRows::class);
        $rows->becomeOne([[$this->item($staying), $this->item($first)]]);
        $rows->becomeOne([[$this->item($staying), $this->item($second)]]);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(['staying-0', 'first-0', 'first-1', 'second-0', 'second-1'], array_column($this->photosOf($staying), 'label'));
        self::assertSame(range(0, 4), array_column($this->photosOf($staying), 'position'));
    }

    /**
     * 500_05 is merged into 500_04. PLAYER_WITH_STRIPE has both in COLLECTION_PUBLIC (ITEM_27 meets ITEM_21).
     */
    public function testAPuzzleMergeKeepsTheLargerNumberEveryPhotoAndMovesPreviouslyOwnedBackOnARevert(): void
    {
        $this->setCopies(CollectionItemFixture::ITEM_27, 2);
        $this->addPhotos(CollectionItemFixture::ITEM_21, 4, 'survivor');
        $this->addPhotos(CollectionItemFixture::ITEM_27, 4, 'merged');
        $previouslyOwned = $this->addPreviouslyOwned(self::OWNER, PuzzleFixture::PUZZLE_500_05);
        self::assertTrue(self::getContainer()->get(IsPuzzleInUse::class)->check(PuzzleFixture::PUZZLE_500_05));

        $mergeRequestId = $this->mergeIntoSurvivor();

        self::assertSame(0, $this->number('SELECT COUNT(*) FROM collection_item WHERE id = :id', ['id' => CollectionItemFixture::ITEM_27]));
        self::assertSame(2, $this->copiesOf(CollectionItemFixture::ITEM_21));
        self::assertSame(
            ['survivor-0', 'survivor-1', 'survivor-2', 'survivor-3', 'merged-0', 'merged-1', 'merged-2', 'merged-3'],
            array_column($this->photosOf(CollectionItemFixture::ITEM_21), 'label'),
            'A moderator\'s merge never deletes a player\'s photo - no cap',
        );
        self::assertSame(PuzzleFixture::PUZZLE_500_04, $this->database->fetchOne('SELECT puzzle_id FROM previously_owned_puzzle WHERE id = :id', ['id' => $previouslyOwned]));

        $audit = $this->text('SELECT snapshot_before FROM puzzle_merge_audit');
        self::assertStringContainsString($previouslyOwned, $audit, 'The audit names the entries it moved');
        self::assertStringNotContainsString('private/copies', $audit, 'Never a photo\'s key in the audit');

        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
        ));
        $this->entityManager->clear();

        self::assertSame(PuzzleFixture::PUZZLE_500_05, $this->database->fetchOne('SELECT puzzle_id FROM previously_owned_puzzle WHERE id = :id', ['id' => $previouslyOwned]));
        // The dropped item is not restored by a revert (as its values), so its photos stay with the survivor's item
        self::assertCount(8, $this->photosOf(CollectionItemFixture::ITEM_21));
    }

    public function testAccountDeletionTakesTheirPhotosHistoryAndSharingAlong(): void
    {
        // ITEM_26: PLAYER_PRIVATE's 500_05 in their system collection
        $leaving = PlayerFixture::PLAYER_PRIVATE;
        $this->addPhotos(CollectionItemFixture::ITEM_26, 2, 'theirs');
        $this->addPreviouslyOwned($leaving, PuzzleFixture::PUZZLE_500_01);
        $this->addPhotos(CollectionItemFixture::ITEM_01, 1, 'stays');
        // They share their main collection with somebody, and somebody shares a collection with them
        $this->entityManager->persist(new CollectionViewer(Uuid::uuid7(), $this->player($leaving), null, $this->player(PlayerFixture::PLAYER_REGULAR), TestClock::now()));
        $this->entityManager->persist(new CollectionViewer(Uuid::uuid7(), $this->player(self::OWNER), $this->collection(self::SOURCE), $this->player($leaving), TestClock::now()));
        $this->entityManager->persist(new CollectionViewer(Uuid::uuid7(), $this->player(self::OWNER), null, $this->player(PlayerFixture::PLAYER_REGULAR), TestClock::now()));
        $this->entityManager->flush();
        $this->entityManager->clear();

        $this->messageBus->dispatch(new DeletePlayer($leaving));

        self::assertSame(0, $this->number('SELECT COUNT(*) FROM copy_photo WHERE player_id = :id', ['id' => $leaving]));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM previously_owned_puzzle WHERE player_id = :id', ['id' => $leaving]));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM collection_viewer WHERE owner_id = :id OR viewer_id = :id', ['id' => $leaving]));
        // Nobody else's
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM copy_photo'));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM collection_viewer'));
    }

    public function testAPhotoAndItsParentsStayTheOwners(): void
    {
        $item = $this->item(CollectionItemFixture::ITEM_01);
        $directory = CopyPhotoLimits::directoryOf(self::OWNER);
        self::assertSame('private/copies/' . self::OWNER . '/', $directory);

        // Only under the owner's own private directory
        foreach (['players/' . self::OWNER . '/a.jpg', CopyPhotoLimits::directoryOf(PlayerFixture::PLAYER_REGULAR) . 'a.jpg', 'private/copies/a.jpg'] as $path) {
            try {
                new CopyPhoto(Uuid::uuid7(), $item, $path, $directory . 'a-thumb.jpg', 0, null, null, TestClock::now());
                self::fail($path);
            } catch (LogicException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }

        $photo = new CopyPhoto(Uuid::uuid7(), $item, $directory . 'a.jpg', $directory . 'a-thumb.jpg', 0, '  box back  ', null, TestClock::now());
        self::assertSame('box back', $photo->caption);
        self::assertSame($item, $photo->collectionItem);
        $photo->changeCaption('   ');
        self::assertNull($photo->caption);
        $photo->changeCaption(str_repeat('ž', CopyPhotoLimits::CAPTION_MAX));
        self::assertSame(CopyPhotoLimits::CAPTION_MAX, mb_strlen((string) $photo->caption));

        foreach ([str_repeat('a', CopyPhotoLimits::CAPTION_MAX + 1), "line\nbreak"] as $refused) {
            try {
                $photo->changeCaption($refused);
                self::fail($refused);
            } catch (InvalidCopyPhotoCaption) {
                self::assertSame(str_repeat('ž', CopyPhotoLimits::CAPTION_MAX), $photo->caption, 'A refused caption changes nothing');
            }
        }

        // Another player's item is never its parent
        $this->expectException(LogicException::class);
        $photo->moveToItem($this->item(CollectionItemFixture::ITEM_26), 0);
    }

    public function testAPhotoHasExactlyOneParent(): void
    {
        $item = $this->item(CollectionItemFixture::ITEM_01);
        $directory = CopyPhotoLimits::directoryOf(self::OWNER);
        $photo = new CopyPhoto(Uuid::uuid7(), $item, $directory . 'a.jpg', $directory . 'a-thumb.jpg', 3, null, null, TestClock::now());
        $this->entityManager->persist($photo);
        $entry = $this->entityManager->find(PreviouslyOwnedPuzzle::class, $this->addPreviouslyOwned(self::OWNER, PuzzleFixture::PUZZLE_500_01));
        self::assertNotNull($entry);

        $photo->moveToPreviouslyOwned($entry, 0);
        $this->entityManager->flush();

        self::assertNull($photo->collectionItem);
        self::assertSame($entry, $photo->previouslyOwnedPuzzle);
        self::assertSame([null, $entry->id->toString()], array_values((array) $this->database->fetchAssociative('SELECT collection_item_id, previously_owned_puzzle_id FROM copy_photo WHERE id = :id', ['id' => $photo->id->toString()])));

        // The database refuses a row without a parent, or with two
        foreach (['collection_item_id = NULL, previously_owned_puzzle_id = NULL', 'collection_item_id = \'' . CollectionItemFixture::ITEM_01 . '\''] as $set) {
            $this->database->createSavepoint('one_parent');

            try {
                $this->database->executeStatement("UPDATE copy_photo SET $set WHERE id = :id", ['id' => $photo->id->toString()]);
                self::fail($set);
            } catch (DriverException $exception) {
                self::assertStringContainsString('custom_copy_photo_one_parent', $exception->getMessage());
            } finally {
                $this->database->rollbackSavepoint('one_parent');
            }
        }
    }

    public function testAListingShowsOnlyPublicCopiesOfItsOwnSellersPhotos(): void
    {
        $listing = new SellSwapListItem(
            Uuid::uuid7(),
            $this->player(self::OWNER),
            // A puzzle they do not offer yet (one listing per player and puzzle)
            $this->puzzle($this->text('SELECT id FROM puzzle WHERE id NOT IN (SELECT puzzle_id FROM sell_swap_list_item WHERE player_id = :player) ORDER BY id LIMIT 1', ['player' => self::OWNER])),
            ListingType::Sell,
            10.0,
            PuzzleCondition::LikeNew,
            null,
            TestClock::now(),
        );
        $this->entityManager->persist($listing);
        $public = 'players/' . self::OWNER . '/listing-' . $listing->id->toString() . '-abc.jpg';
        $this->entityManager->persist(new ListingPhoto(Uuid::uuid7(), $listing, null, $public, 0, TestClock::now()));
        $this->entityManager->flush();

        self::assertSame([$public => true], self::getContainer()->get(GetStoredFileReferences::class)->referencedAmong([$public]));

        $this->expectException(LogicException::class);
        new ListingPhoto(Uuid::uuid7(), $listing, null, CopyPhotoLimits::directoryOf(self::OWNER) . 'a.jpg', 1, TestClock::now());
    }

    public function testACollectionIsSharedOnlyByItsOwnerAndNeverWithThemselves(): void
    {
        $owner = $this->player(self::OWNER);

        foreach (
            [
            static fn (self $test) => new CollectionViewer(Uuid::uuid7(), $owner, null, $owner, TestClock::now()),
            static fn (self $test) => new CollectionViewer(Uuid::uuid7(), $test->player(PlayerFixture::PLAYER_REGULAR), $test->collection(self::SOURCE), $owner, TestClock::now()),
            ] as $refused
        ) {
            try {
                $refused($this);
                self::fail('Refused');
            } catch (LogicException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }

        // One row per viewer of the main collection, also without a collection id to compare
        $this->entityManager->persist(new CollectionViewer(Uuid::uuid7(), $owner, null, $this->player(PlayerFixture::PLAYER_REGULAR), TestClock::now()));
        $this->entityManager->flush();
        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
        $this->entityManager->persist(new CollectionViewer(Uuid::uuid7(), $owner, null, $this->player(PlayerFixture::PLAYER_REGULAR), TestClock::now()));
        $this->entityManager->flush();
    }

    private function mergeIntoSurvivor(): string
    {
        $mergeRequestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            sourcePuzzleId: PuzzleFixture::PUZZLE_500_04,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            duplicatePuzzleIds: [PuzzleFixture::PUZZLE_500_05],
        ));
        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
            mergedName: 'Merged puzzle',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_TREFL,
            selectedImagePuzzleId: null,
        ));
        $this->entityManager->clear();

        return $mergeRequestId;
    }

    private function addPhotos(string $itemId, int $count, string $label): void
    {
        $item = $this->item($itemId);
        $directory = CopyPhotoLimits::directoryOf($item->player->id->toString());

        for ($i = 0; $i < $count; $i++) {
            $name = $label . '-' . $i . '-' . substr($itemId, -6);
            $this->entityManager->persist(new CopyPhoto(
                id: Uuid::uuid7(),
                belongsTo: $item,
                path: $directory . $name . '.jpg',
                thumbnailPath: $directory . $name . '-thumb.jpg',
                position: $i,
                caption: $label . '-' . $i,
                uploadMetadata: null,
                createdAt: TestClock::now(),
            ));
        }

        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    private function addPreviouslyOwned(string $playerId, string $puzzleId): string
    {
        $entry = new PreviouslyOwnedPuzzle(
            id: Uuid::uuid7(),
            player: $this->player($playerId),
            puzzle: $this->puzzle($puzzleId),
            soldSwappedItem: null,
            copies: 1,
            comment: 'Sold at the club',
            collectionNames: ['Favorites'],
            ownedSince: TestClock::now()->modify('-1 year'),
            leftAt: TestClock::now(),
            how: HowPuzzleLeft::Sold,
        );
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry->id->toString();
    }

    private function setCopies(string $itemId, int $copies): void
    {
        $this->item($itemId)->changeCopies($copies);
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    /**
     * @return list<array{id: string, path: string, thumbnail_path: string, position: int, caption: null|string, label: string}>
     */
    private function photosOf(string $itemId): array
    {
        /** @var list<array{id: string, path: string, thumbnail_path: string, position: int|string, caption: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            'SELECT id, path, thumbnail_path, position, caption FROM copy_photo WHERE collection_item_id = :id ORDER BY position, id',
            ['id' => $itemId],
        );

        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'path' => $row['path'],
            'thumbnail_path' => $row['thumbnail_path'],
            'position' => (int) $row['position'],
            'caption' => $row['caption'],
            'label' => (string) $row['caption'],
        ], $rows);
    }

    private function copiesOf(string $itemId): int
    {
        return $this->number('SELECT copies FROM collection_item WHERE id = :id', ['id' => $itemId]);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function number(string $sql, array $parameters = []): int
    {
        $value = $this->database->fetchOne($sql, $parameters);
        self::assertIsNumeric($value, $sql);

        return (int) $value;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function text(string $sql, array $parameters = []): string
    {
        $value = $this->database->fetchOne($sql, $parameters);
        self::assertIsString($value, $sql);

        return $value;
    }

    private function itemId(string $puzzleId, string $collectionId): string
    {
        $id = $this->findItemId($puzzleId, $collectionId);
        self::assertNotNull($id);

        return $id;
    }

    private function findItemId(string $puzzleId, string $collectionId): null|string
    {
        $id = $this->database->fetchOne(
            'SELECT id FROM collection_item WHERE player_id = :player AND puzzle_id = :puzzle AND collection_id = :collection',
            ['player' => self::OWNER, 'puzzle' => $puzzleId, 'collection' => $collectionId],
        );

        return is_string($id) ? $id : null;
    }

    private function item(string $itemId): CollectionItem
    {
        $item = $this->entityManager->find(CollectionItem::class, $itemId);
        self::assertNotNull($item);

        return $item;
    }

    private function player(string $playerId): Player
    {
        $player = $this->entityManager->find(Player::class, $playerId);
        self::assertNotNull($player);

        return $player;
    }

    private function puzzle(string $puzzleId): Puzzle
    {
        $puzzle = $this->entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($puzzle);

        return $puzzle;
    }

    private function collection(string $collectionId): Collection
    {
        $collection = $this->entityManager->find(Collection::class, $collectionId);
        self::assertNotNull($collection);

        return $collection;
    }
}
