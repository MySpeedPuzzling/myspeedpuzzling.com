<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Message\DeleteEventPhotoFiles;
use SpeedPuzzling\Web\Message\PruneEventPhotoFiles;
use SpeedPuzzling\Web\MessageHandler\DeleteEventPhotoFilesHandler;
use SpeedPuzzling\Web\MessageHandler\PruneEventPhotoFilesHandler;
use SpeedPuzzling\Web\Query\GetStoredFileReferences;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\EventPhotoLimits;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The objects of event photos (docs/features/galleries.md §4.2): deleted after the commit when no row references them
 * (DeleteEventPhotoFiles), pruned when a crash left them without a row (PruneEventPhotoFiles) - never anything but an
 * event photo, never a referenced one. The storage is the suite's in-memory object storage.
 */
final class EventPhotoFilesCleanUpTest extends KernelTestCase
{
    use EventPhotoCleanUpScenario;

    private const string EVENT = CompetitionFixture::COMPETITION_WJPC_2024;

    public function testAReferencedPhotoIsKnownToTheCleanUps(): void
    {
        self::bootKernel();
        $path = self::eventPhoto(self::getContainer()->get(Connection::class), self::EVENT, 'community', PlayerFixture::PLAYER_REGULAR);

        self::assertSame([$path => true], self::getContainer()->get(GetStoredFileReferences::class)->referencedAmong([$path, EventPhotoLimits::pathForCommunity(self::EVENT)]));
    }

    public function testOnlyUnreferencedEventPhotosAreDeleted(): void
    {
        self::bootKernel();
        $filesystem = self::getContainer()->get(Filesystem::class);
        $referenced = self::eventPhoto(self::getContainer()->get(Connection::class), self::EVENT, 'official', PlayerFixture::PLAYER_ADMIN);
        $gone = EventPhotoLimits::pathForCommunity(self::EVENT);
        $logo = 'competitions/' . self::EVENT . '-1733000000.png';
        $somebodysPhoto = 'players/' . PlayerFixture::PLAYER_REGULAR . '/finished.jpg';

        foreach ([$referenced, $gone, $logo, $somebodysPhoto] as $path) {
            $filesystem->write($path, 'jpeg');
        }

        self::getContainer()->get(DeleteEventPhotoFilesHandler::class)(new DeleteEventPhotoFiles([$referenced, $gone, $logo, $somebodysPhoto]));

        self::assertFalse($filesystem->fileExists($gone));

        foreach ([$referenced, $logo, $somebodysPhoto] as $path) {
            self::assertTrue($filesystem->fileExists($path), "$path stays");
        }
    }

    public function testThePruneDeletesOldEventPhotosNothingReferencesAndNothingElse(): void
    {
        self::bootKernel();
        $filesystem = self::getContainer()->get(Filesystem::class);
        $old = TestClock::now()->modify('-' . (PruneEventPhotoFilesHandler::KEEP_HOURS + 1) . ' hours')->getTimestamp();
        $fresh = TestClock::now()->modify('-' . (PruneEventPhotoFilesHandler::KEEP_HOURS - 1) . ' hours')->getTimestamp();

        $orphans = [EventPhotoLimits::pathForCommunity(self::EVENT), EventPhotoLimits::pathForOfficial(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024)];
        $referenced = self::eventPhoto(self::getContainer()->get(Connection::class), self::EVENT, 'community', PlayerFixture::PLAYER_REGULAR);
        $tooYoung = EventPhotoLimits::pathForCommunity(self::EVENT);
        $logo = 'competitions/' . self::EVENT . '-1733000000.png';
        $notAPhoto = 'competitions/' . self::EVENT . '/photos/notes.txt';

        foreach ([...$orphans, $referenced, $logo, $notAPhoto] as $path) {
            $filesystem->write($path, 'jpeg', ['timestamp' => $old]);
        }

        $filesystem->write($tooYoung, 'jpeg', ['timestamp' => $fresh]);

        $deleted = self::getContainer()->get(PruneEventPhotoFilesHandler::class)(new PruneEventPhotoFiles());

        self::assertSame(2, $deleted);

        foreach ($orphans as $path) {
            self::assertFalse($filesystem->fileExists($path), "$path: old, nothing references it");
        }

        foreach ([$referenced, $tooYoung, $logo, $notAPhoto] as $path) {
            self::assertTrue($filesystem->fileExists($path), "$path stays");
        }
    }
}
