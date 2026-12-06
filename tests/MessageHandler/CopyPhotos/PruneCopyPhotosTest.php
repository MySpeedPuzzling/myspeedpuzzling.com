<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\CopyPhotos;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\MessageHandler\PruneCopyPhotosHandler;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `myspeedpuzzling:prune-copy-photos` (daily, docs/features/collections/home-collection/README.md "Photos of your
 * copy"): objects under private/copies/ older than a day that no row references - a photo whose row went with its
 * item or the account, one stored for a request whose transaction then failed. The storage is the suite's in-memory
 * object storage (its Last-Modified follows the test clock).
 */
final class PruneCopyPhotosTest extends KernelTestCase
{
    public function testOldObjectsNothingReferencesGoEverythingElseStays(): void
    {
        $kernel = self::bootKernel();
        $container = self::getContainer();
        $filesystem = $container->get(Filesystem::class);
        $old = TestClock::now()->modify('-' . (PruneCopyPhotosHandler::KEEP_HOURS + 1) . ' hours')->getTimestamp();
        $fresh = TestClock::now()->modify('-' . (PruneCopyPhotosHandler::KEEP_HOURS - 1) . ' hours')->getTimestamp();

        $owner = CopyPhotoLimits::directoryOf(PlayerFixture::PLAYER_WITH_STRIPE);
        $somebodyElse = CopyPhotoLimits::directoryOf(PlayerFixture::PLAYER_REGULAR);
        $orphans = [$owner . str_repeat('a', 32) . '.jpg', $owner . str_repeat('a', 32) . '-thumb.jpg', $somebodyElse . str_repeat('b', 32) . '.jpg'];
        $referenced = [$owner . str_repeat('c', 32) . '.jpg', $owner . str_repeat('c', 32) . '-thumb.jpg'];
        $tooYoung = $owner . str_repeat('d', 32) . '.jpg';
        $notACopyPhoto = 'tmp-uploads/' . PlayerFixture::PLAYER_WITH_STRIPE . '/' . str_repeat('e', 32);

        foreach ([...$orphans, ...$referenced, $notACopyPhoto] as $path) {
            $filesystem->write($path, 'jpeg', ['timestamp' => $old]);
        }

        $filesystem->write($tooYoung, 'jpeg', ['timestamp' => $fresh]);

        $entityManager = $container->get(EntityManagerInterface::class);
        $item = $entityManager->find(CollectionItem::class, CollectionItemFixture::ITEM_01);
        self::assertNotNull($item);
        $entityManager->persist(new CopyPhoto(Uuid::uuid7(), $item, $referenced[0], $referenced[1], 0, null, null, TestClock::now()));
        $entityManager->flush();

        $application = new Application($kernel);
        $tester = new CommandTester($application->find('myspeedpuzzling:prune-copy-photos'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Deleted 3 photo objects', $tester->getDisplay());

        foreach ($orphans as $path) {
            self::assertFalse($filesystem->fileExists($path), "$path: old, nothing references it");
        }

        foreach ([...$referenced, $tooYoung, $notACopyPhoto] as $path) {
            self::assertTrue($filesystem->fileExists($path), "$path stays");
        }
    }
}
