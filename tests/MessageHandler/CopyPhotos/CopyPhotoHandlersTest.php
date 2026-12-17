<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\CopyPhotos;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Imagick;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Exceptions\CopyPhotoLimitReached;
use SpeedPuzzling\Web\Exceptions\CopyPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\CopyPhotoUnreadable;
use SpeedPuzzling\Web\Exceptions\InvalidCopyPhotoCaption;
use SpeedPuzzling\Web\Exceptions\NotPossibleOnThisList;
use SpeedPuzzling\Web\Message\AddCopyPhoto;
use SpeedPuzzling\Web\Message\CaptionCopyPhoto;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Message\MoveCopyPhoto;
use SpeedPuzzling\Web\Message\RemoveCopyPhoto;
use SpeedPuzzling\Web\MessageHandler\DeleteCopyPhotoObjectsHandler;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Value\CopyPhotoMove;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * docs/features/collections/home-collection/README.md "Photos of your copy": adding (stored privately as a JPEG and a
 * 480 px thumbnail, at most 6), removing (the row now, the objects after the commit - only when nothing else references
 * them), moving and captioning - always only the owner's own photo of the given item.
 *
 * Fixtures: PLAYER_WITH_STRIPE owns ITEM_01 and ITEM_02 (COLLECTION_PUBLIC); PLAYER_REGULAR is somebody else.
 */
final class CopyPhotoHandlersTest extends KernelTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string OTHER = PlayerFixture::PLAYER_REGULAR;
    private const string ITEM = CollectionItemFixture::ITEM_01;
    private const string OTHER_ITEM_OF_OWNER = CollectionItemFixture::ITEM_02;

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

    public function testAPhotoIsStoredPrivatelyAsAJpegWithAThumbnailAfterTheLastOne(): void
    {
        $this->addRows(self::ITEM, 2);

        $id = Uuid::uuid7();
        // A PNG: kept as a JPEG, as every photo of a copy
        $this->messageBus->dispatch(new AddCopyPhoto($id, self::ITEM, self::OWNER, $this->upload(ExifPhotos::png(1200, 900, ExifPhotos::iphoneExif()), 'png')));

        $row = $this->database->fetchAssociative('SELECT * FROM copy_photo WHERE id = :id', ['id' => $id->toString()]);
        self::assertIsArray($row);
        self::assertSame(self::ITEM, $row['collection_item_id']);
        self::assertSame(self::OWNER, $row['player_id']);
        self::assertSame(2, $row['position'], 'After the last photo');
        self::assertNull($row['caption']);

        $directory = CopyPhotoLimits::directoryOf(self::OWNER);
        self::assertIsString($row['path']);
        self::assertIsString($row['thumbnail_path']);
        self::assertMatchesRegularExpression('~^' . preg_quote($directory, '~') . '[0-9a-f]{32}\.jpg$~', $row['path']);
        self::assertSame(substr($row['path'], 0, -4) . '-thumb.jpg', $row['thumbnail_path']);
        self::assertStringStartsWith('private/copies/', $row['path']);

        foreach ([$row['path'] => 1200, $row['thumbnail_path'] => 480] as $path => $longerSide) {
            self::assertTrue($this->filesystem->fileExists($path));
            $content = $this->filesystem->read($path);
            self::assertSame("\xFF\xD8", substr($content, 0, 2), "$path is a JPEG");
            self::assertSame('image/jpeg', $this->filesystem->mimeType($path));

            $image = new Imagick();
            $image->readImageBlob($content);
            self::assertSame($longerSide, max($image->getImageWidth(), $image->getImageHeight()), "$path size");
            self::assertSame([], $image->getImageProperties('exif:*'), "$path carries no EXIF");
        }

        // What the file carried, summarised before the strip (docs/features/upload-image-metadata.md)
        self::assertIsString($row['upload_metadata']);
        self::assertStringContainsString('Apple', $row['upload_metadata']);
    }

    public function testAListOfPuzzlesSomebodyDoesNotHaveTakesNoPhotosAndKeepsThoseItHas(): void
    {
        $this->addRows(self::ITEM, 1);
        $this->database->executeStatement("UPDATE collection SET type = 'sold' WHERE id = (SELECT collection_id FROM collection_item WHERE id = :item)", ['item' => self::ITEM]);

        try {
            $this->messageBus->dispatch(new AddCopyPhoto(Uuid::uuid7(), self::ITEM, self::OWNER, $this->upload(ExifPhotos::png(1200, 900, ExifPhotos::iphoneExif()), 'png')));
            self::fail('A copy that is not there was photographed');
        } catch (NotPossibleOnThisList) {
        }

        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM copy_photo WHERE collection_item_id = :item', ['item' => self::ITEM]));
    }

    /**
     * The common case - a JPEG straight from a phone (kept as the optimiser left it) - and a HEIC (converted): both
     * stored as JPEGs without EXIF. The HEIC is a real one encoded here (ExifPhotos::heic() is a container no decoder
     * can show), and ImageMagick writes no EXIF into a HEIC - so what the file carried is checked on the JPEG.
     */
    public function testAJpegAndAHeicFromAPhoneAreStoredWithoutTheirExif(): void
    {
        foreach (['jpg' => ExifPhotos::iphoneJpeg(800, 600), 'heic' => self::realHeic(800, 600)] as $extension => $content) {
            $id = Uuid::uuid7();
            $this->messageBus->dispatch(new AddCopyPhoto($id, self::ITEM, self::OWNER, $this->upload($content, $extension)));

            $row = $this->database->fetchAssociative('SELECT path, thumbnail_path, upload_metadata FROM copy_photo WHERE id = :id', ['id' => $id->toString()]);
            self::assertIsArray($row);
            if ($extension === 'jpg') {
                self::assertIsString($row['upload_metadata']);
                self::assertStringContainsString('Apple', $row['upload_metadata']);
            }

            foreach ([$row['path'], $row['thumbnail_path']] as $path) {
                self::assertIsString($path);
                $stored = $this->filesystem->read($path);
                self::assertSame("\xFF\xD8", substr($stored, 0, 2), "$extension: $path is a JPEG");
                self::assertSame('image/jpeg', $this->filesystem->mimeType($path));

                $image = new Imagick();
                $image->readImageBlob($stored);
                self::assertSame([], $image->getImageProperties('exif:*'), "$extension: $path carries no EXIF");
                self::assertStringNotContainsString('Apple', $stored, "$extension: $path carries no maker");
            }
        }
    }

    public function testASeventhPhotoIsRefusedAndNothingIsStored(): void
    {
        $this->addRows(self::ITEM, CopyPhotoLimits::MAX_PER_ITEM);
        $objectsBefore = $this->objectCount();

        try {
            $this->messageBus->dispatch(new AddCopyPhoto(Uuid::uuid7(), self::ITEM, self::OWNER, $this->upload(ExifPhotos::jpeg(40, 30, null))));
            self::fail('A 7th photo must be refused');
        } catch (CopyPhotoLimitReached) {
        }

        self::assertSame(CopyPhotoLimits::MAX_PER_ITEM, $this->photoCount(self::ITEM));
        self::assertSame($objectsBefore, $this->objectCount(), 'Refused before anything was written');
    }

    public function testAFileThatIsNoPictureIsRefused(): void
    {
        try {
            $this->messageBus->dispatch(new AddCopyPhoto(Uuid::uuid7(), self::ITEM, self::OWNER, $this->upload('not a picture at all')));
            self::fail('Not a picture');
        } catch (CopyPhotoUnreadable) {
        }

        self::assertSame(0, $this->photoCount(self::ITEM));
    }

    public function testAnotherPlayersItemIsNotFound(): void
    {
        $this->expectException(CollectionItemNotFound::class);

        $this->messageBus->dispatch(new AddCopyPhoto(Uuid::uuid7(), self::ITEM, self::OTHER, $this->upload(ExifPhotos::jpeg(40, 30, null))));
    }

    public function testAnotherPlayersPhotoOrAPhotoOfAnotherItemIsNotFound(): void
    {
        [$photo] = $this->addRows(self::ITEM, 1);

        $attempts = [
            'somebody else' => [
                new RemoveCopyPhoto(self::ITEM, $photo, self::OTHER),
                new MoveCopyPhoto(self::ITEM, $photo, self::OTHER, CopyPhotoMove::Right),
                new CaptionCopyPhoto(self::ITEM, $photo, self::OTHER, 'Mine now'),
            ],
            'through another item of the owner' => [
                new RemoveCopyPhoto(self::OTHER_ITEM_OF_OWNER, $photo, self::OWNER),
                new MoveCopyPhoto(self::OTHER_ITEM_OF_OWNER, $photo, self::OWNER, CopyPhotoMove::Right),
                new CaptionCopyPhoto(self::OTHER_ITEM_OF_OWNER, $photo, self::OWNER, 'Wrong item'),
            ],
        ];

        foreach ($attempts as $who => $messages) {
            foreach ($messages as $message) {
                self::assertInstanceOf(CopyPhotoNotFound::class, $this->refusal($message), $message::class . " by $who must be refused");
            }
        }

        self::assertSame(1, $this->photoCount(self::ITEM));
        self::assertNull($this->database->fetchOne('SELECT caption FROM copy_photo WHERE id = :id', ['id' => $photo]));
    }

    public function testARemovedPhotosObjectsGoAfterTheCommitOnlyWhenNothingElseReferencesThem(): void
    {
        [$shared, $own] = $this->addRows(self::ITEM, 2, writeObjects: true);
        $sharedPaths = $this->pathsOf($shared);
        $ownPaths = $this->pathsOf($own);

        // Another row on the same objects (a copied collection item)
        $this->addRowOn(self::OTHER_ITEM_OF_OWNER, $sharedPaths);

        $this->messageBus->dispatch(new RemoveCopyPhoto(self::ITEM, $shared, self::OWNER));
        $this->messageBus->dispatch(new RemoveCopyPhoto(self::ITEM, $own, self::OWNER));

        self::assertSame(0, $this->photoCount(self::ITEM), 'The rows go at once');

        $queued = $this->queuedObjectDeletes();
        self::assertSame([$sharedPaths, $ownPaths], array_map(static fn (DeleteCopyPhotoObjects $message): array => $message->paths, $queued));

        foreach ([...$sharedPaths, ...$ownPaths] as $path) {
            self::assertTrue($this->filesystem->fileExists($path), 'Nothing is deleted before the queue runs it');
        }

        $handler = self::getContainer()->get(DeleteCopyPhotoObjectsHandler::class);
        foreach ($queued as $message) {
            $handler($message);
        }

        foreach ($sharedPaths as $path) {
            self::assertTrue($this->filesystem->fileExists($path), 'Still referenced by the other item');
        }

        foreach ($ownPaths as $path) {
            self::assertFalse($this->filesystem->fileExists($path), 'Referenced by nothing any more');
        }
    }

    public function testMovingSwapsWithTheNeighbourAndStopsAtTheEnds(): void
    {
        [$a, $b, $c] = $this->addRows(self::ITEM, 3);

        $this->messageBus->dispatch(new MoveCopyPhoto(self::ITEM, $b, self::OWNER, CopyPhotoMove::Left));
        self::assertSame([$b, $a, $c], $this->order(self::ITEM));

        $this->messageBus->dispatch(new MoveCopyPhoto(self::ITEM, $b, self::OWNER, CopyPhotoMove::Left));
        self::assertSame([$b, $a, $c], $this->order(self::ITEM), 'The first one stays first');

        $this->messageBus->dispatch(new MoveCopyPhoto(self::ITEM, $a, self::OWNER, CopyPhotoMove::Right));
        self::assertSame([$b, $c, $a], $this->order(self::ITEM));

        $this->messageBus->dispatch(new MoveCopyPhoto(self::ITEM, $a, self::OWNER, CopyPhotoMove::Right));
        self::assertSame([$b, $c, $a], $this->order(self::ITEM), 'The last one stays last');

        self::assertEquals(
            [0, 1, 2],
            $this->database->fetchFirstColumn('SELECT position FROM copy_photo WHERE collection_item_id = :item ORDER BY position', ['item' => self::ITEM]),
            'Positions are numbered again without gaps',
        );
    }

    public function testACaptionIsPlainShortTextAndEmptyMeansNone(): void
    {
        [$photo] = $this->addRows(self::ITEM, 1);

        $this->messageBus->dispatch(new CaptionCopyPhoto(self::ITEM, $photo, self::OWNER, '  Two pieces missing  '));
        self::assertSame('Two pieces missing', $this->captionOf($photo));

        foreach ([str_repeat('x', CopyPhotoLimits::CAPTION_MAX + 1), "line\x07bell"] as $refused) {
            try {
                $this->messageBus->dispatch(new CaptionCopyPhoto(self::ITEM, $photo, self::OWNER, $refused));
                self::fail('Refused: ' . $refused);
            } catch (InvalidCopyPhotoCaption) {
                self::assertSame('Two pieces missing', $this->captionOf($photo), 'A refused caption changes nothing');
            }
        }

        $this->messageBus->dispatch(new CaptionCopyPhoto(self::ITEM, $photo, self::OWNER, str_repeat('é', CopyPhotoLimits::CAPTION_MAX)));
        self::assertSame(str_repeat('é', CopyPhotoLimits::CAPTION_MAX), $this->captionOf($photo), 'Characters, not bytes');

        $this->messageBus->dispatch(new CaptionCopyPhoto(self::ITEM, $photo, self::OWNER, '   '));
        self::assertNull($this->captionOf($photo));
    }

    private static function realHeic(int $width, int $height): string
    {
        $image = new Imagick();
        $image->newPseudoImage($width, $height, 'gradient:skyblue-darkgreen');
        $image->setImageFormat('heic');
        $blob = $image->getImageBlob();
        $image->clear();

        return $blob;
    }

    private function refusal(object $message): null|\Throwable
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (\Throwable $refusal) {
            return $refusal;
        }

        return null;
    }

    /**
     * @return list<string> the new photos' ids, in their order
     */
    private function addRows(string $itemId, int $count, bool $writeObjects = false): array
    {
        $item = $this->entityManager->find(CollectionItem::class, $itemId);
        self::assertNotNull($item);
        $directory = CopyPhotoLimits::directoryOf($item->player->id->toString());
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $id = Uuid::uuid7();
            $name = $directory . bin2hex(random_bytes(16));
            $this->entityManager->persist(new CopyPhoto($id, $item, $name . '.jpg', $name . '-thumb.jpg', $i, null, null, TestClock::now()));
            $ids[] = $id->toString();

            if ($writeObjects) {
                $this->filesystem->write($name . '.jpg', ExifPhotos::jpeg(40, 30, null));
                $this->filesystem->write($name . '-thumb.jpg', ExifPhotos::jpeg(20, 15, null));
            }
        }

        $this->entityManager->flush();
        $this->entityManager->clear();

        return $ids;
    }

    /**
     * @param list<string> $paths
     */
    private function addRowOn(string $itemId, array $paths): void
    {
        $item = $this->entityManager->find(CollectionItem::class, $itemId);
        self::assertNotNull($item);
        $this->entityManager->persist(new CopyPhoto(Uuid::uuid7(), $item, $paths[0], $paths[1], 0, null, null, TestClock::now()));
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    /**
     * @return list<string>
     */
    private function pathsOf(string $photoId): array
    {
        $row = $this->database->fetchAssociative('SELECT path, thumbnail_path FROM copy_photo WHERE id = :id', ['id' => $photoId]);
        self::assertIsArray($row);
        self::assertIsString($row['path']);
        self::assertIsString($row['thumbnail_path']);

        return [$row['path'], $row['thumbnail_path']];
    }

    /**
     * @return list<DeleteCopyPhotoObjects>
     */
    private function queuedObjectDeletes(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $messages = [];

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof DeleteCopyPhotoObjects) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * @return list<string>
     */
    private function order(string $itemId): array
    {
        /** @var list<string> */
        return $this->database->fetchFirstColumn('SELECT id FROM copy_photo WHERE collection_item_id = :item ORDER BY position, id', ['item' => $itemId]);
    }

    private function captionOf(string $photoId): null|string
    {
        $caption = $this->database->fetchOne('SELECT caption FROM copy_photo WHERE id = :id', ['id' => $photoId]);

        return is_string($caption) ? $caption : null;
    }

    private function photoCount(string $itemId): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM copy_photo WHERE collection_item_id = :item', ['item' => $itemId]);
        self::assertIsInt($count);

        return $count;
    }

    private function objectCount(): int
    {
        return count($this->filesystem->listContents(CopyPhotoLimits::STORAGE_PREFIX, true)->toArray());
    }

    private function upload(string $content, string $extension = 'jpg'): UploadedFile
    {
        return new UploadedFile(ExifPhotos::file($content, $extension), 'photo.' . $extension, null, null, true);
    }
}
