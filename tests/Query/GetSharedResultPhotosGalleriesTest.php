<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Results\GalleryView;
use SpeedPuzzling\Web\Results\SharedResultPhoto;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\GalleryResolvedBy;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * GetSharedResultPhotos for galleries and an event's Community finishes (docs/features/galleries.md §3.2, §3.3, §5.1).
 *
 * Shown to others (seeded): TIME_37 (Jane - private - alone), TIME_12 (John's pair with Jane), TIME_08 (John, three
 * photos), TIME_33 (Michael). Jane's album: TIME_37, TIME_12. John's album: TIME_12, TIME_08, TIME_33 (Michael's - never
 * John's own, D3).
 */
final class GetSharedResultPhotosGalleriesTest extends KernelTestCase
{
    private const string JOHN = PlayerFixture::PLAYER_REGULAR;
    private const string JANE = PlayerFixture::PLAYER_PRIVATE;
    private const string MICHAEL = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string JANE_ALBUM = '018d000a-0000-0000-0000-000000000001';
    private const string JOHN_ALBUM = '018d000a-0000-0000-0000-000000000002';

    protected function setUp(): void
    {
        self::bootKernel();
        $this->photos(PuzzleSolvingTimeFixture::TIME_37, 'jane', 1);
        $this->photos(PuzzleSolvingTimeFixture::TIME_12, 'pair', 1);
        $this->photos(PuzzleSolvingTimeFixture::TIME_08, 'john', 3);
        $this->photos(PuzzleSolvingTimeFixture::TIME_33, 'michael', 1);
        $this->album(self::JANE_ALBUM, self::JANE, [PuzzleSolvingTimeFixture::TIME_37, PuzzleSolvingTimeFixture::TIME_12]);
        $this->album(self::JOHN_ALBUM, self::JOHN, [PuzzleSolvingTimeFixture::TIME_12, PuzzleSolvingTimeFixture::TIME_08, PuzzleSolvingTimeFixture::TIME_33]);
    }

    public function testAPrivateOwnersOwnPhotosAreInTheirGalleryWhileTheGridStaysAsItWas(): void
    {
        $query = $this->query();

        self::assertSame([], $query->ofPlayer(self::JANE, 50), 'The grid of a private player is empty for a guest, as before');
        self::assertSame(['jane-cover', 'pair-cover'], self::paths($query->ofGallery($this->view(self::JANE_ALBUM, self::JANE, null), GalleryResolvedBy::Token, 50)));
        self::assertSame(2, $query->summaryOfGallery($this->view(self::JANE_ALBUM, self::JANE, null), GalleryResolvedBy::Token)->count);
    }

    public function testAPrivateTeammateStaysMaskedInsideAPublicOwnersGallery(): void
    {
        $query = $this->query();
        $guest = $this->view(self::JOHN_ALBUM, self::JOHN, null);

        // Michael's result is not John's own (D3); the pair with private Jane is hidden from a guest
        self::assertSame(['john-cover', 'john-second', 'john-third'], self::paths($query->ofGallery($guest, GalleryResolvedBy::Token, 50)));
        self::assertSame(3, $query->summaryOfGallery($guest, GalleryResolvedBy::Token)->count);

        // Michael is on Jane's allow list (PrivateProfileViewerFixture): the pair shows - in the album's order
        TestingViewer::signIn(self::getContainer(), self::MICHAEL);
        self::assertSame(['pair-cover', 'john-cover', 'john-second', 'john-third'], self::paths($query->ofGallery($this->view(self::JOHN_ALBUM, self::JOHN, self::MICHAEL), GalleryResolvedBy::Token, 50)));
        self::assertSame(['pair-cover'], self::paths($query->ofGallery($this->view(self::JOHN_ALBUM, self::JOHN, self::MICHAEL), GalleryResolvedBy::Token, 1)));
        self::assertSame(['john-second'], self::paths($query->ofGallery($this->view(self::JOHN_ALBUM, self::JOHN, self::MICHAEL), GalleryResolvedBy::Token, 1, 2)));

        // Reached by id (an admin on a report) = what the gallery shows to everybody: no allow list of the viewer's own
        self::assertSame(['john-cover', 'john-second', 'john-third'], self::paths($query->ofGallery($this->view(self::JOHN_ALBUM, self::JOHN, self::MICHAEL), GalleryResolvedBy::Id, 50)));
        self::assertSame(3, $query->summaryOfGallery($this->view(self::JOHN_ALBUM, self::JOHN, self::MICHAEL), GalleryResolvedBy::Id)->count);

        // ...unless a block stands between the viewer and a member: the allow list loses, the pair goes
        $this->connection()->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::MICHAEL, 'blocked' => self::JANE],
        );
        TestingViewer::signIn(self::getContainer(), self::MICHAEL);
        self::assertSame(['john-cover', 'john-second', 'john-third'], self::paths($query->ofGallery($this->view(self::JOHN_ALBUM, self::JOHN, self::MICHAEL), GalleryResolvedBy::Token, 50)));
    }

    public function testTheOwnerSeesExactlyWhatAGuestWithTheLinkSees(): void
    {
        TestingViewer::signIn(self::getContainer(), self::JOHN);
        $query = $this->query();

        // John is in the pair himself and Jane did not reveal herself to guests: his link does not show it, nor to him
        self::assertSame(
            self::paths($query->ofGallery($this->view(self::JOHN_ALBUM, self::JOHN, null), GalleryResolvedBy::Token, 50)),
            self::paths($query->ofGallery($this->view(self::JOHN_ALBUM, self::JOHN, self::JOHN), GalleryResolvedBy::Token, 50)),
        );
        self::assertSame(['john-cover', 'john-second', 'john-third'], self::paths($query->ofGallery($this->view(self::JOHN_ALBUM, self::JOHN, self::JOHN), GalleryResolvedBy::Id, 50)));
    }

    public function testAnItemIsListedOnlyWhileItsResultIsShownToOthers(): void
    {
        $query = $this->query();
        $guest = $this->view(self::JANE_ALBUM, self::JANE, null);

        $this->connection()->executeStatement('UPDATE result_media SET photos_public = false WHERE puzzle_solving_time_id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_37]);
        self::assertSame(['pair-cover'], self::paths($query->ofGallery($guest, GalleryResolvedBy::Token, 50)), 'Switched off');

        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_12]);
        self::assertSame([], self::paths($query->ofGallery($guest, GalleryResolvedBy::Token, 50)), 'Needs verification');
    }

    public function testTheOwnersOwnBlocksDoNotChangeWhatTheirLinkShows(): void
    {
        $query = $this->query();
        // Jane blocks John, the tracker of her pair: her view of her own link stays what a guest with it sees
        $this->block(self::JANE, self::JOHN);
        TestingViewer::signIn(self::getContainer(), self::JANE);
        self::assertSame(['jane-cover', 'pair-cover'], self::paths($query->ofGallery($this->view(self::JANE_ALBUM, self::JANE, self::JANE), GalleryResolvedBy::Token, 50)));
        self::assertSame(['jane-cover', 'pair-cover'], self::paths($query->ofGallery($this->view(self::JANE_ALBUM, self::JANE, self::JANE), GalleryResolvedBy::Id, 50)));
        self::assertSame(2, $query->summaryOfGallery($this->view(self::JANE_ALBUM, self::JANE, self::JANE), GalleryResolvedBy::Token)->count);
    }

    public function testAnotherViewersBlocksStillApplyInsideAGallery(): void
    {
        $query = $this->query();
        // Michael is on Jane's allow list (PrivateProfileViewerFixture): her album shows him both
        TestingViewer::signIn(self::getContainer(), self::MICHAEL);
        self::assertSame(['jane-cover', 'pair-cover'], self::paths($query->ofGallery($this->view(self::JANE_ALBUM, self::JANE, self::MICHAEL), GalleryResolvedBy::Token, 50)));

        // ...until he blocks John, the tracker of her pair: the pair goes, by token and by id
        $this->block(self::MICHAEL, self::JOHN);
        TestingViewer::signIn(self::getContainer(), self::MICHAEL);
        self::assertSame(['jane-cover'], self::paths($query->ofGallery($this->view(self::JANE_ALBUM, self::JANE, self::MICHAEL), GalleryResolvedBy::Token, 50)));
        self::assertSame(['jane-cover'], self::paths($query->ofGallery($this->view(self::JANE_ALBUM, self::JANE, self::MICHAEL), GalleryResolvedBy::Id, 50)));
        self::assertSame(1, $query->summaryOfGallery($this->view(self::JANE_ALBUM, self::JANE, self::MICHAEL), GalleryResolvedBy::Token)->count);
    }

    public function testAnItemOfAHiddenPuzzleIsNotListedUntilItsDate(): void
    {
        $connection = $this->connection();

        // TIME_37 is of PUZZLE_500_02, the pair (TIME_12) of PUZZLE_1000_01
        foreach (['hide_until', 'hide_image_until'] as $column) {
            $connection->executeStatement("UPDATE puzzle SET {$column} = '2099-12-31 00:00:00' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_02]);
            self::assertSame(['pair-cover'], $this->janesAlbumAndWall(), $column . ' in the future');

            $connection->executeStatement("UPDATE puzzle SET {$column} = '2000-01-01 00:00:00' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_02]);
            self::assertSame(['jane-cover', 'pair-cover'], $this->janesAlbumAndWall(), $column . ' passed');
        }
    }

    public function testAnImportedResultIsNotListed(): void
    {
        $connection = $this->connection();
        $createdVia = $connection->fetchOne('SELECT created_via FROM puzzle_solving_time WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_37]);

        // Jane stays its tracker: only "imported" decides
        $connection->executeStatement("UPDATE puzzle_solving_time SET created_via = 'event_import' WHERE id = :id", ['id' => PuzzleSolvingTimeFixture::TIME_37]);
        self::assertSame(['pair-cover'], $this->janesAlbumAndWall());

        $connection->executeStatement('UPDATE puzzle_solving_time SET created_via = :via WHERE id = :id', ['via' => $createdVia, 'id' => PuzzleSolvingTimeFixture::TIME_37]);
        self::assertSame(['jane-cover', 'pair-cover'], $this->janesAlbumAndWall());
    }

    public function testATeamResultIsListedOnlyWhileItsTrackerShowsItsPhotos(): void
    {
        $connection = $this->connection();

        // The pair is John's to switch (he tracked it), not Jane's - her album and wall follow his switch
        $connection->executeStatement('UPDATE result_media SET photos_public = false WHERE puzzle_solving_time_id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_12]);
        self::assertSame(['jane-cover'], $this->janesAlbumAndWall());

        $connection->executeStatement('UPDATE result_media SET photos_public = true WHERE puzzle_solving_time_id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_12]);
        self::assertSame(['jane-cover', 'pair-cover'], $this->janesAlbumAndWall());
    }

    public function testAnItemOfAResultTheOwnerWasEditedOutOfIsGone(): void
    {
        $query = $this->query();
        // Jane leaves the pair: it is not hers any more (D3), whatever her album says
        $this->connection()->executeStatement(
            "UPDATE puzzle_solving_time SET team = json_build_object('team_id', NULL, 'puzzlers', json_build_array(json_build_object('player_id', CAST(:john AS TEXT), 'player_name', 'John', 'player_code', 'john', 'player_country', NULL, 'is_private', false), json_build_object('player_id', NULL, 'player_name', 'Guest', 'player_code', NULL, 'player_country', NULL, 'is_private', false))) WHERE id = :id",
            ['id' => PuzzleSolvingTimeFixture::TIME_12, 'john' => self::JOHN],
        );

        self::assertSame(['jane-cover'], self::paths($query->ofGallery($this->view(self::JANE_ALBUM, self::JANE, null), GalleryResolvedBy::Token, 50)));
    }

    public function testThePhotoWallIsThePlayersOwnGridForAPublicOwnerAndTheirLinkForAPrivateOne(): void
    {
        $query = $this->query();

        self::assertSame(
            self::paths($query->ofPlayer(self::JOHN, 50)),
            self::paths($query->ofGallery($this->wall(self::JOHN, null), GalleryResolvedBy::Token, 50)),
        );
        self::assertSame(['john-cover', 'john-second', 'john-third'], self::paths($query->ofGallery($this->wall(self::JOHN, null), GalleryResolvedBy::Token, 50)));
        // Jane's grid is empty for a guest; her wall, once she shares it, shows her photos - her pair with public John too
        self::assertSame(['jane-cover', 'pair-cover'], self::paths($query->ofGallery($this->wall(self::JANE, null), GalleryResolvedBy::Token, 50)));
        self::assertSame(2, $query->summaryOfGallery($this->wall(self::JANE, null), GalleryResolvedBy::Token)->count);
    }

    public function testAnEventsCommunityFinishesKeepEveryRuleOfTheEvent(): void
    {
        $query = $this->query();
        $connection = $this->connection();
        $event = CompetitionFixture::COMPETITION_WJPC_2024;
        $this->photos(PuzzleSolvingTimeFixture::TIME_09, 'wjpc-john', 1);
        $this->photos(PuzzleSolvingTimeFixture::TIME_10, 'wjpc-jane', 1);
        $this->photos(PuzzleSolvingTimeFixture::TIME_11, 'wjpc-admin', 2);

        $listed = self::paths($query->communityOfCompetition($event, 50));
        sort($listed);
        // Jane is private: never listed for a guest
        self::assertSame(['wjpc-admin-cover', 'wjpc-admin-second', 'wjpc-john-cover'], $listed);
        self::assertSame(3, $query->summaryOfCompetition($event)->count);
        self::assertSame([], $query->communityOfCompetition(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, 50), 'Another event');

        // The team hid one finish
        $connection->executeStatement(
            'INSERT INTO event_hidden_result (id, competition_id, puzzle_solving_time_id, hidden_by_id, hidden_at) VALUES (:id, :event, :time, NULL, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'event' => $event, 'time' => PuzzleSolvingTimeFixture::TIME_11],
        );
        self::assertSame(['wjpc-john-cover'], self::paths($query->communityOfCompetition($event, 50)));

        // A round of the event keeps the puzzle's picture back (unboxed, results never published): nothing of it
        $connection->executeStatement('UPDATE competition_round SET unboxed = true, results_first_published_at = NULL WHERE id = :round', ['round' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);
        $connection->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, unboxed, hide_until_round_starts, reveal_mode, hides_everywhere) SELECT :id, :round, :puzzle, false, false, 'automatic', false WHERE NOT EXISTS (SELECT 1 FROM competition_round_puzzle WHERE round_id = :round AND puzzle_id = :puzzle)",
            ['id' => Uuid::uuid7()->toString(), 'round' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
        );
        self::assertSame([], $query->communityOfCompetition($event, 50));
        self::assertSame(0, $query->summaryOfCompetition($event)->count);

        $connection->executeStatement('UPDATE competition_round SET results_first_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :round', ['round' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);
        self::assertSame(['wjpc-john-cover'], self::paths($query->communityOfCompetition($event, 50)), 'Published: the picture is out');

        // A draft event shows nothing
        $connection->executeStatement('UPDATE competition SET is_draft = true WHERE id = :event', ['event' => $event]);
        self::assertSame([], $query->communityOfCompetition($event, 50));
        self::assertSame([], $query->communityOfCompetition('not-a-uuid', 50));
    }

    /**
     * What a guest with the link sees of Jane's album - asserted equal to her photo wall's
     *
     * @return list<string>
     */
    private function janesAlbumAndWall(): array
    {
        $query = $this->query();
        $album = self::paths($query->ofGallery($this->view(self::JANE_ALBUM, self::JANE, null), GalleryResolvedBy::Token, 50));
        self::assertSame($album, self::paths($query->ofGallery($this->wall(self::JANE, null), GalleryResolvedBy::Token, 50)), 'The wall lists the same');
        self::assertSame(count($album), $query->summaryOfGallery($this->view(self::JANE_ALBUM, self::JANE, null), GalleryResolvedBy::Token)->count);

        return $album;
    }

    private function block(string $blockerId, string $blockedId): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blockerId, 'blocked' => $blockedId],
        );
    }

    /**
     * @param list<SharedResultPhoto> $photos
     * @return list<string> `john-second` for players/p/john-second.jpg
     */
    private static function paths(array $photos): array
    {
        return array_map(static fn (SharedResultPhoto $photo): string => basename($photo->path, '.jpg'), $photos);
    }

    private function view(string $galleryId, string $ownerId, null|string $viewerId): GalleryView
    {
        return self::galleryView($galleryId, GallerySource::Album, $ownerId, $viewerId);
    }

    private function wall(string $ownerId, null|string $viewerId): GalleryView
    {
        return self::galleryView('018d000a-0000-0000-0000-0000000000ff', GallerySource::PhotoWall, $ownerId, $viewerId);
    }

    private static function galleryView(string $galleryId, GallerySource $source, string $ownerId, null|string $viewerId): GalleryView
    {
        return new GalleryView(
            galleryId: $galleryId,
            source: $source,
            visibility: GalleryVisibility::Link,
            title: null,
            description: null,
            shareToken: OnlineToken::generate(),
            linkStoppedAt: null,
            coverSolvingTimeId: null,
            linkSharedWhilePrivate: true,
            hiddenByModerators: false,
            updatedAt: TestClock::now(),
            ownerId: $ownerId,
            ownerName: null,
            ownerCode: 'owner',
            ownerAvatar: null,
            ownerIsPrivate: false,
            viewerId: $viewerId,
            blockedEitherWay: false,
            viewerOnAllowList: false,
            viewerChosen: false,
        );
    }

    /**
     * @param list<string> $timeIds in the album's order
     */
    private function album(string $galleryId, string $ownerId, array $timeIds): void
    {
        $connection = $this->connection();
        $connection->executeStatement(
            "INSERT INTO gallery (id, owner_id, source, title, description, visibility, share_token, link_shared_while_private, created_at, updated_at) VALUES (:id, :owner, 'album', 'Album', NULL, 'link', :token, false, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => $galleryId, 'owner' => $ownerId, 'token' => OnlineToken::generate()],
        );

        foreach ($timeIds as $index => $timeId) {
            $connection->executeStatement(
                'INSERT INTO gallery_item (id, gallery_id, puzzle_solving_time_id, sort, added_at) VALUES (:id, :gallery, :time, :sort, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'gallery' => $galleryId, 'time' => $timeId, 'sort' => $index + 1],
            );
        }
    }

    private function photos(string $timeId, string $prefix, int $count): void
    {
        $connection = $this->connection();
        $names = ['cover', 'second', 'third'];
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/' . $prefix . '-cover.jpg', 'id' => $timeId]);

        for ($position = 2; $position <= $count; $position++) {
            $connection->executeStatement(
                'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES (:photo, :id, :path, :position, NULL, ' . TestClock::SQL_NOW . ')',
                ['photo' => Uuid::uuid7()->toString(), 'id' => $timeId, 'path' => 'players/p/' . $prefix . '-' . $names[$position - 1] . '.jpg', 'position' => $position],
            );
        }

        $connection->executeStatement(
            'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true',
            ['id' => $timeId],
        );
    }

    private function query(): GetSharedResultPhotos
    {
        return self::getContainer()->get(GetSharedResultPhotos::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
