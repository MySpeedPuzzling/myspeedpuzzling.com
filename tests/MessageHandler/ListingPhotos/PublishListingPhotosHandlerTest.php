<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\ListingPhotos;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Exceptions\CopyPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\ListingPhotosLimitReached;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\AdminRemoveListing;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Message\PublishListingPhotos;
use SpeedPuzzling\Web\Message\RemoveCopyPhoto;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Message\RemovePuzzleFromCollection;
use SpeedPuzzling\Web\Message\RemovePuzzleFromSellSwapList;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Value\ListingPhotoLimits;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * D3 (docs/features/collections/home-collection/README.md "On a listing"): the photos a listing shows are exactly the
 * ticked ones - public COPIES of the seller's private photos; unticking, removing or selling the listing takes the
 * copies away after the commit, the private photos are never touched.
 *
 * Fixtures: PLAYER_WITH_STRIPE lists PUZZLE_500_02 as SELLSWAP_02 and owns it as ITEM_02 (and ITEM_18, ITEM_23);
 * ITEM_01 is their PUZZLE_500_01. PLAYER_REGULAR is somebody else.
 */
final class PublishListingPhotosHandlerTest extends KernelTestCase
{
    private const string SELLER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LISTING = SellSwapListItemFixture::SELLSWAP_02;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private EntityManagerInterface $entityManager;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->database = $container->get(Connection::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->filesystem = $container->get(Filesystem::class);
    }

    public function testATickedPhotoIsCopiedToAPublicKeyAndThePrivateOneStays(): void
    {
        [$first, $second] = $this->addPhotos(CollectionItemFixture::ITEM_02, 2);
        $third = $this->addPhotos(CollectionItemFixture::ITEM_18, 1)[0];

        $this->publish([$third, $first]);

        $rows = $this->listingPhotos();
        self::assertCount(2, $rows);
        self::assertSame([$third, $first], array_column($rows, 'copy_photo_id'), 'In the order they were ticked');
        self::assertSame([0, 1], array_column($rows, 'position'));

        foreach ($rows as $row) {
            self::assertMatchesRegularExpression('~^players/' . self::SELLER . '/listing-' . self::LISTING . '-[0-9a-f]{16}\.jpg$~', $row['path']);
            self::assertStringNotContainsString('private/', $row['path']);
            self::assertTrue($this->filesystem->fileExists($row['path']));
            self::assertSame($this->filesystem->read($this->pathOf((string) $row['copy_photo_id'])), $this->filesystem->read($row['path']), 'A copy of the photo');
            self::assertTrue($this->filesystem->fileExists($this->pathOf((string) $row['copy_photo_id'])), 'The private photo stays');
        }

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item_photo WHERE copy_photo_id = :id', ['id' => $second]));
    }

    public function testPublishingAgainKeepsWhatIsShownAndTakesAwayWhatIsUnticked(): void
    {
        [$first, $second] = $this->addPhotos(CollectionItemFixture::ITEM_02, 2);
        $this->publish([$first, $second]);
        $before = array_column($this->listingPhotos(), 'path', 'copy_photo_id');

        $this->publish([$second]);

        $rows = $this->listingPhotos();
        self::assertSame([$second], array_column($rows, 'copy_photo_id'));
        self::assertSame($before[$second], $rows[0]['path'], 'Kept, not copied again');
        self::assertSame(0, $rows[0]['position']);
        self::assertSame([[$before[$first]]], $this->queuedDeletes(), 'The unticked public copy goes after the commit');

        $this->publish([]);

        self::assertSame([], $this->listingPhotos());
    }

    public function testTwoRowsOfOneObjectAreOnePhoto(): void
    {
        $photo = $this->addPhotos(CollectionItemFixture::ITEM_02, 1)[0];
        $twin = $this->addPhotoAt(CollectionItemFixture::ITEM_18, $this->pathOf($photo));

        $this->publish([$photo, $twin]);

        self::assertCount(1, $this->listingPhotos());
    }

    public function testOnlyTheSellersOwnPhotosOfTheListedPuzzle(): void
    {
        $photo = $this->addPhotos(CollectionItemFixture::ITEM_02, 1)[0];
        $ofAnotherPuzzle = $this->addPhotos(CollectionItemFixture::ITEM_01, 1)[0];
        $ofAnotherPlayer = $this->addPhotos(CollectionItemFixture::ITEM_08, 1)[0];

        self::assertInstanceOf(CopyPhotoNotFound::class, $this->refusal(new PublishListingPhotos(self::SELLER, self::LISTING, [$ofAnotherPuzzle])));
        self::assertInstanceOf(CopyPhotoNotFound::class, $this->refusal(new PublishListingPhotos(self::SELLER, self::LISTING, [$ofAnotherPlayer])));
        self::assertInstanceOf(CopyPhotoNotFound::class, $this->refusal(new PublishListingPhotos(self::SELLER, self::LISTING, [Uuid::uuid7()->toString()])));
        self::assertInstanceOf(SellSwapListItemNotFound::class, $this->refusal(new PublishListingPhotos(PlayerFixture::PLAYER_REGULAR, self::LISTING, [$photo])));
        self::assertSame([], $this->listingPhotos());
    }

    public function testAtMostTheLimit(): void
    {
        $photos = $this->addPhotos(CollectionItemFixture::ITEM_02, ListingPhotoLimits::MAX_PER_LISTING + 1);

        self::assertInstanceOf(ListingPhotosLimitReached::class, $this->refusal(new PublishListingPhotos(self::SELLER, self::LISTING, $photos)));
        self::assertSame([], $this->listingPhotos());

        $this->publish(array_slice($photos, 0, ListingPhotoLimits::MAX_PER_LISTING));
        self::assertCount(ListingPhotoLimits::MAX_PER_LISTING, $this->listingPhotos());
    }

    public function testAPrivatePhotoGoneAnyOtherWayTakesItsPublicCopyWithIt(): void
    {
        // The database cascades (sell_swap_list_item_photo.copy_photo_id ON DELETE CASCADE): a collection deleted, an
        // import's Undo - no orphan tile is left on the listing
        [$first, $second] = $this->addPhotos(CollectionItemFixture::ITEM_02, 2);
        $this->publish([$first, $second]);

        $this->database->executeStatement('DELETE FROM copy_photo WHERE id = :id', ['id' => $first]);

        self::assertSame([$second], array_column($this->listingPhotos(), 'copy_photo_id'));
    }

    public function testRemovingThePuzzleFromTheCollectionTakesItsPhotosOffTheListing(): void
    {
        $photo = $this->addPhotos(CollectionItemFixture::ITEM_02, 1)[0];
        $this->publish([$photo]);

        // ITEM_02 = PUZZLE_500_02 in COLLECTION_PUBLIC; the listing stays, the photos of the removed item go
        $this->messageBus->dispatch(new RemovePuzzleFromCollection(self::SELLER, PuzzleFixture::PUZZLE_500_02, CollectionFixture::COLLECTION_PUBLIC));

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM copy_photo WHERE id = :id', ['id' => $photo]));
        self::assertSame([], $this->listingPhotos());
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item WHERE id = :id', ['id' => self::LISTING]));
    }

    public function testDeletingThePrivatePhotoTakesItOffTheListingToo(): void
    {
        [$first, $second] = $this->addPhotos(CollectionItemFixture::ITEM_02, 2);
        $this->publish([$first, $second]);
        $public = $this->listingPhotos()[0]['path'];
        $private = $this->pathOf($first);
        $this->clearQueue();

        // Jan 2026-12-06: "deleting a photo must go off everywhere"
        $this->messageBus->dispatch(new RemoveCopyPhoto(CollectionItemFixture::ITEM_02, $first, self::SELLER));

        self::assertSame([$second], array_column($this->listingPhotos(), 'copy_photo_id'), 'The other photo stays shown');
        $queued = array_merge(...$this->queuedDeletes());
        self::assertContains($public, $queued, 'The public copy is deleted after the commit');
        self::assertContains($private, $queued, 'And the private photo itself');
    }

    public function testSellingTheListingTakesItsPublicCopiesAwayAndThePhotosGoToPreviouslyOwned(): void
    {
        $photo = $this->addPhotos(CollectionItemFixture::ITEM_02, 1)[0];
        $this->publish([$photo]);
        $public = $this->listingPhotos()[0]['path'];
        $this->clearQueue();

        $this->messageBus->dispatch(new MarkPuzzleAsSoldOrSwapped(self::LISTING, self::SELLER, null));

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item_photo'));
        self::assertSame([[$public]], $this->queuedDeletes());
        self::assertNotNull(
            $this->database->fetchOne('SELECT previously_owned_puzzle_id FROM copy_photo WHERE id = :id', ['id' => $photo]),
            'The private photo itself is kept with the entry',
        );
    }

    public function testRemovingTheListingTakesItsPublicCopiesAway(): void
    {
        $photo = $this->addPhotos(CollectionItemFixture::ITEM_02, 1)[0];
        $this->publish([$photo]);
        $public = $this->listingPhotos()[0]['path'];
        $this->clearQueue();

        $this->messageBus->dispatch(new RemovePuzzleFromSellSwapList(self::SELLER, PuzzleFixture::PUZZLE_500_02));

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item_photo'));
        self::assertSame([[$public]], $this->queuedDeletes());
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM copy_photo WHERE id = :id', ['id' => $photo]));
    }

    public function testAnAdminRemovingTheListingTakesItsPublicCopiesAway(): void
    {
        $photo = $this->addPhotos(CollectionItemFixture::ITEM_02, 1)[0];
        $this->publish([$photo]);
        $this->clearQueue();

        $this->messageBus->dispatch(new AdminRemoveListing(self::LISTING, PlayerFixture::PLAYER_ADMIN));

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item_photo'));
        self::assertCount(1, $this->queuedDeletes());
    }

    /**
     * @param list<string> $copyPhotoIds
     * @param list<string> $kept
     */
    private function publish(array $copyPhotoIds, array $kept = []): void
    {
        $this->messageBus->dispatch(new PublishListingPhotos(self::SELLER, self::LISTING, $copyPhotoIds, $kept));
        $this->entityManager->clear();
    }

    private function refusal(object $message): null|\Throwable
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (\Throwable $refusal) {
            return $refusal;
        } finally {
            $this->entityManager->clear();
        }

        return null;
    }

    /**
     * @return list<string> photo ids, with their objects written
     */
    private function addPhotos(string $itemId, int $count): array
    {
        $item = $this->entityManager->find(CollectionItem::class, $itemId);
        self::assertNotNull($item);
        $directory = CopyPhotoLimits::directoryOf($item->player->id->toString());
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $id = Uuid::uuid7();
            $name = $directory . bin2hex(random_bytes(16));
            $this->filesystem->write($name . '.jpg', ExifPhotos::jpeg(40, 30, null));
            $this->entityManager->persist(new CopyPhoto($id, $item, $name . '.jpg', $name . '-thumb.jpg', $i, null, null, TestClock::now()));
            $ids[] = $id->toString();
        }

        $this->entityManager->flush();
        $this->entityManager->clear();

        return $ids;
    }

    private function addPhotoAt(string $itemId, string $path): string
    {
        $item = $this->entityManager->find(CollectionItem::class, $itemId);
        self::assertNotNull($item);
        $id = Uuid::uuid7();
        $this->entityManager->persist(new CopyPhoto($id, $item, $path, substr($path, 0, -4) . '-thumb.jpg', 0, null, null, TestClock::now()));
        $this->entityManager->flush();
        $this->entityManager->clear();

        return $id->toString();
    }

    private function pathOf(string $copyPhotoId): string
    {
        $path = $this->database->fetchOne('SELECT path FROM copy_photo WHERE id = :id', ['id' => $copyPhotoId]);
        self::assertIsString($path);

        return $path;
    }

    /**
     * @return list<array{id: string, copy_photo_id: null|string, path: string, position: int}>
     */
    private function listingPhotos(): array
    {
        /** @var list<array{id: string, copy_photo_id: null|string, path: string, position: int}> */
        return $this->database->fetchAllAssociative(
            'SELECT id, copy_photo_id, path, position FROM sell_swap_list_item_photo WHERE listing_id = :listing ORDER BY position, id',
            ['listing' => self::LISTING],
        );
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function clearQueue(): void
    {
        $this->transport()->reset();
    }

    /**
     * @return list<list<string>>
     */
    private function queuedDeletes(): array
    {
        $paths = [];

        foreach ($this->transport()->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof DeleteCopyPhotoObjects) {
                $paths[] = $message->paths;
            }
        }

        return $paths;
    }
}
