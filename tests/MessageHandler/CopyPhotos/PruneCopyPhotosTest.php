<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\CopyPhotos;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Entity\ListingPhoto;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\MessageHandler\PruneCopyPhotosHandler;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Value\ListingPhotoLimits;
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

    /**
     * A listing photo's row can go by a database cascade (its private photo's item or collection removed) or a publish
     * can fail after the copy - its public object is pruned like a private one. Nothing else in a player's public
     * directory is touched, referenced or not (avatars, finish photos have their own clean-ups).
     */
    public function testOldListingPhotosNothingReferencesGoTheRestOfThePublicDirectoryStays(): void
    {
        $kernel = self::bootKernel();
        $container = self::getContainer();
        $filesystem = $container->get(Filesystem::class);
        $old = TestClock::now()->modify('-' . (PruneCopyPhotosHandler::KEEP_HOURS + 1) . ' hours')->getTimestamp();
        $fresh = TestClock::now()->modify('-' . (PruneCopyPhotosHandler::KEEP_HOURS - 1) . ' hours')->getTimestamp();

        $orphan = ListingPhotoLimits::pathFor(PlayerFixture::PLAYER_WITH_STRIPE, SellSwapListItemFixture::SELLSWAP_01);
        $referenced = ListingPhotoLimits::pathFor(PlayerFixture::PLAYER_WITH_STRIPE, SellSwapListItemFixture::SELLSWAP_01);
        $tooYoung = ListingPhotoLimits::pathFor(PlayerFixture::PLAYER_WITH_STRIPE, SellSwapListItemFixture::SELLSWAP_01);
        $notAListingPhoto = 'players/' . PlayerFixture::PLAYER_WITH_STRIPE . '/finished-' . str_repeat('f', 16) . '.jpg';

        foreach ([$orphan, $referenced, $notAListingPhoto] as $path) {
            $filesystem->write($path, 'jpeg', ['timestamp' => $old]);
        }

        $filesystem->write($tooYoung, 'jpeg', ['timestamp' => $fresh]);

        $entityManager = $container->get(EntityManagerInterface::class);
        $listing = $entityManager->find(SellSwapListItem::class, SellSwapListItemFixture::SELLSWAP_01);
        self::assertNotNull($listing);
        $entityManager->persist(new ListingPhoto(Uuid::uuid7(), $listing, null, $referenced, 0, TestClock::now()));
        $entityManager->flush();

        $application = new Application($kernel);
        $tester = new CommandTester($application->find('myspeedpuzzling:prune-copy-photos'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Deleted 1 photo objects', $tester->getDisplay());
        self::assertFalse($filesystem->fileExists($orphan), 'old, nothing references it');

        foreach ([$referenced, $tooYoung, $notAListingPhoto] as $path) {
            self::assertTrue($filesystem->fileExists($path), "$path stays");
        }
    }

    public function testOnlyKeysMadeForListingPhotosCount(): void
    {
        self::assertTrue(ListingPhotoLimits::isListingPhotoPath(ListingPhotoLimits::pathFor(PlayerFixture::PLAYER_WITH_STRIPE, SellSwapListItemFixture::SELLSWAP_01)));
        self::assertFalse(ListingPhotoLimits::isListingPhotoPath('players/' . PlayerFixture::PLAYER_WITH_STRIPE . '/avatar.jpg'));
        self::assertFalse(ListingPhotoLimits::isListingPhotoPath('players/' . PlayerFixture::PLAYER_WITH_STRIPE . '/sub/listing-' . SellSwapListItemFixture::SELLSWAP_01 . '-0123456789abcdef.jpg'));
        self::assertFalse(ListingPhotoLimits::isListingPhotoPath('private/copies/' . PlayerFixture::PLAYER_WITH_STRIPE . '/listing-' . SellSwapListItemFixture::SELLSWAP_01 . '-0123456789abcdef.jpg'));
    }
}
