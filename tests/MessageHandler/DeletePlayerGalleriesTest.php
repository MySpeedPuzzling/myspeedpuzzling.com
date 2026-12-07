<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DeletePlayerStoredFiles;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Account deletion (docs/features/galleries.md §4.7): the player's galleries go, and so do they as somebody else's
 * chosen viewer; their Community uploads go with their objects (DeletePlayerStoredFiles::$paths); the Official photos
 * they uploaded for an event stay, without them; their hides and hidden photos stay, without them.
 */
final class DeletePlayerGalleriesTest extends KernelTestCase
{
    use EventPhotoCleanUpScenario;

    private const string DELETED = PlayerFixture::PLAYER_REGULAR;
    private const string OTHER = PlayerFixture::PLAYER_WITH_FAVORITES;

    public function testGalleriesAndCommunityUploadsGoOfficialPhotosStay(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $event = CompetitionFixture::COMPETITION_WJPC_2024;

        $ownAlbum = self::galleryOf($database, self::DELETED);
        $ownWall = self::galleryOf($database, self::DELETED, 'photo_wall');
        $othersAlbum = self::galleryOf($database, self::OTHER);
        $this->chosen($database, $ownAlbum, self::DELETED, self::OTHER);
        $this->chosen($database, $othersAlbum, self::OTHER, self::DELETED);

        $community = self::eventPhoto($database, $event, 'community', self::DELETED);
        $official = self::eventPhoto($database, $event, 'official', self::DELETED);
        $othersCommunity = self::eventPhoto($database, $event, 'community', self::OTHER);
        $database->executeStatement('UPDATE event_photo SET hidden_by_id = :player, hidden_at = ' . TestClock::SQL_NOW . ' WHERE path = :path', ['player' => self::DELETED, 'path' => $othersCommunity]);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeletePlayer(self::DELETED));

        self::assertSame(0, $database->fetchOne('SELECT COUNT(*) FROM gallery WHERE id IN (:own, :wall)', ['own' => $ownAlbum, 'wall' => $ownWall]));
        self::assertSame(1, $database->fetchOne('SELECT COUNT(*) FROM gallery WHERE id = :id', ['id' => $othersAlbum]), 'Somebody else\'s gallery stays');
        self::assertSame(0, $database->fetchOne('SELECT COUNT(*) FROM gallery_viewer WHERE viewer_id = :p OR owner_id = :p', ['p' => self::DELETED]));

        self::assertFalse($database->fetchOne('SELECT 1 FROM event_photo WHERE path = :path', ['path' => $community]));
        self::assertSame(
            ['official_uploader_id' => null, 'kind' => 'official'],
            $database->fetchAssociative('SELECT official_uploader_id, kind FROM event_photo WHERE path = :path', ['path' => $official]),
            'An Official photo is the event\'s',
        );
        self::assertNull($database->fetchOne('SELECT hidden_by_id FROM event_photo WHERE path = :path', ['path' => $othersCommunity]));

        $queued = self::queued(DeletePlayerStoredFiles::class);
        self::assertCount(1, $queued);
        self::assertContains($community, $queued[0]->paths);
        self::assertNotContains($official, $queued[0]->paths);
        self::assertNotContains($othersCommunity, $queued[0]->paths);
    }

    private function chosen(Connection $database, string $galleryId, string $ownerId, string $viewerId): void
    {
        $database->executeStatement(
            'INSERT INTO gallery_viewer (id, gallery_id, owner_id, viewer_id, added_at) VALUES (:id, :gallery, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'gallery' => $galleryId, 'owner' => $ownerId, 'viewer' => $viewerId],
        );
    }
}
