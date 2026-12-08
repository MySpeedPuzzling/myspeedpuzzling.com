<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\GalleryItem;
use SpeedPuzzling\Web\Exceptions\GalleryFull;
use SpeedPuzzling\Web\Exceptions\GalleryLimitReached;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Exceptions\PrivateOwnerMustConfirmLink;
use SpeedPuzzling\Web\Message\AddResultsToGallery;
use SpeedPuzzling\Web\Message\ChangeGalleryVisibility;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Message\DeleteGallery;
use SpeedPuzzling\Web\Message\EditGallery;
use SpeedPuzzling\Web\Message\PickGalleryCover;
use SpeedPuzzling\Web\Message\RemoveResultFromGallery;
use SpeedPuzzling\Web\Message\ReorderGallery;
use SpeedPuzzling\Web\Message\ResetGalleryLink;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Results\GalleryItemsAdded;
use SpeedPuzzling\Web\Services\Gallery\GalleryItemsAppender;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\GalleryLimits;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Albums (docs/features/galleries.md §4.1, §8, §10.3 G2): the 3-gallery cap on from day one (Q 7), the items' rules
 * (D3: the owner's own finishes with a photo, not imported), order, cover, sharing by link (D15) and its private-owner
 * confirmation (D5).
 *
 * John (PLAYER_REGULAR) tracked TIME_06/07/08 alone and TIME_12 with Jane (PLAYER_PRIVATE); Jane tracked TIME_02.
 */
final class GalleryAlbumHandlersTest extends KernelTestCase
{
    private const string JOHN = PlayerFixture::PLAYER_REGULAR;
    private const string JANE = PlayerFixture::PLAYER_PRIVATE;
    private const string MICHAEL = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testAFreePlayersFourthGalleryIsRefusedAndTheWallNeverCounts(): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO gallery (id, owner_id, source, visibility, share_token, link_shared_while_private, created_at, updated_at) VALUES (gen_random_uuid(), :owner, 'photo_wall', 'link', :token, false, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['owner' => self::JOHN, 'token' => 'WaLLtoken1234567890abc'],
        );

        for ($i = 1; $i <= GalleryLimits::FREE; $i++) {
            $this->create(self::JOHN, 'Album ' . $i);
        }

        try {
            $this->create(self::JOHN, 'One too many');
            self::fail('The fourth album of a free player is refused');
        } catch (HandlerFailedException $exception) {
            $previous = $exception->getPrevious();
            self::assertInstanceOf(GalleryLimitReached::class, $previous);
            self::assertSame(3, $previous->cap);
        }

        self::assertSame(3, $this->albums(self::JOHN));
    }

    /**
     * Two tabs both showed "New gallery" at 2 albums: the cap is counted by the handler inside the owner's lock
     * (CreateGallery::lockKey(), SerializedByLockMessagesTest), never from what the page saw - the second create meets
     * the cap, whatever the forms read
     */
    public function testTwoCreatesStartedBelowTheCapNeverPassIt(): void
    {
        $this->create(self::JOHN, 'First');
        $this->create(self::JOHN, 'Second');
        $tabs = [
            new CreateGallery(Uuid::uuid7()->toString(), self::JOHN, 'Tab one', null, GalleryVisibility::OnlyMe),
            new CreateGallery(Uuid::uuid7()->toString(), self::JOHN, 'Tab two', null, GalleryVisibility::OnlyMe),
        ];
        self::assertSame($tabs[0]->lockKey(), $tabs[1]->lockKey());

        $this->bus()->dispatch($tabs[0]);

        try {
            $this->bus()->dispatch($tabs[1]);
            self::fail('The second tab passes the cap');
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(GalleryLimitReached::class, $exception->getPrevious());
        }

        self::assertSame(GalleryLimits::FREE, $this->albums(self::JOHN));
    }

    public function testAMemberHasNoCap(): void
    {
        for ($i = 1; $i <= GalleryLimits::FREE + 2; $i++) {
            $this->create(self::MEMBER, 'Album ' . $i);
        }

        self::assertSame(5, $this->albums(self::MEMBER));
    }

    public function testALapsedMemberKeepsEveryGalleryCanStillFillThemButMakesNoNewOne(): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO membership (id, player_id, created_at, ends_at, platform) VALUES (gen_random_uuid(), :player, " . TestClock::SQL_NOW . " - INTERVAL '1 year', " . TestClock::SQL_NOW . " + INTERVAL '30 days', 'web')",
            ['player' => self::MICHAEL],
        );

        $galleries = [];

        for ($i = 1; $i <= 5; $i++) {
            $galleries[] = $this->create(self::MICHAEL, 'Album ' . $i);
        }

        // The membership ends
        $this->connection()->executeStatement('UPDATE membership SET ends_at = ' . TestClock::SQL_NOW . " - INTERVAL '1 day' WHERE player_id = :player", ['player' => self::MICHAEL]);

        try {
            $this->create(self::MICHAEL, 'Sixth');
            self::fail('A lapsed member makes no new gallery');
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(GalleryLimitReached::class, $exception->getPrevious());
        }

        self::assertSame(5, $this->albums(self::MICHAEL), 'Every gallery stays');

        $this->photo(PuzzleSolvingTimeFixture::TIME_04);
        $added = $this->add($galleries[4], self::MICHAEL, [PuzzleSolvingTimeFixture::TIME_04]);
        self::assertSame(1, $added->added, 'A kept gallery can still be filled');
        $this->bus()->dispatch(new ChangeGalleryVisibility($galleries[4], self::MICHAEL, GalleryVisibility::Link));
        self::assertSame('link', $this->gallery($galleries[4])['visibility'], '…and shared');
    }

    public function testAPrivatePlayerSharesANewGalleryByLinkOnlyAfterTheWarning(): void
    {
        try {
            $this->create(self::JANE, 'Mine', GalleryVisibility::Link);
            self::fail('The warning first');
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(PrivateOwnerMustConfirmLink::class, $exception->getPrevious());
        }

        self::assertSame(0, $this->albums(self::JANE), 'Nothing was created');

        $galleryId = $this->create(self::JANE, 'Mine', GalleryVisibility::Link, privateOwnerConfirmed: true);
        $gallery = $this->gallery($galleryId);
        self::assertSame('link', $gallery['visibility']);
        self::assertTrue($gallery['link_shared_while_private']);

        // Only me needs no warning
        $this->create(self::JANE, 'Only mine');
        self::assertSame(2, $this->albums(self::JANE));
    }

    /**
     * G3: an album is also "Chosen people" or "On my profile" - neither needs a private owner's warning (they show it to
     * nobody new: the chosen people and the profile's audience both need the allow list), and leaving the link for them
     * ends it. The profile never turns into a link: entering the link takes a new token (D15).
     */
    public function testChosenPeopleAndTheProfileAreOfferedAndNeverTurnIntoALink(): void
    {
        foreach ([GalleryVisibility::Chosen, GalleryVisibility::Profile] as $visibility) {
            $galleryId = $this->create(self::JANE, 'G3 ' . $visibility->value, $visibility);
            self::assertSame($visibility->value, $this->gallery($galleryId)['visibility'], 'A private owner needs no warning for ' . $visibility->value);
        }

        $galleryId = $this->create(self::JOHN, 'Album', GalleryVisibility::Link);
        $linkToken = $this->gallery($galleryId)['share_token'];

        $this->bus()->dispatch(new ChangeGalleryVisibility($galleryId, self::JOHN, GalleryVisibility::Profile));
        self::assertSame('profile', $this->gallery($galleryId)['visibility']);
        self::assertNull($this->gallery($galleryId)['link_stopped_at'], 'Only a stop to Only me lets the old link be used again');

        $this->bus()->dispatch(new ChangeGalleryVisibility($galleryId, self::JOHN, GalleryVisibility::Link, reuseOldLink: true));
        self::assertSame('link', $this->gallery($galleryId)['visibility']);
        self::assertNotSame($linkToken, $this->gallery($galleryId)['share_token'], 'A token shown on the profile never silently becomes a link');

        $this->bus()->dispatch(new ChangeGalleryVisibility($galleryId, self::JOHN, GalleryVisibility::Chosen));
        self::assertSame('chosen', $this->gallery($galleryId)['visibility']);
    }

    public function testOnlyTheOwnersOwnFinishesWithAPhotoGoInOnceEach(): void
    {
        $this->photo(PuzzleSolvingTimeFixture::TIME_08);
        $this->photo(PuzzleSolvingTimeFixture::TIME_12); // John tracked it with Jane
        $this->photo(PuzzleSolvingTimeFixture::TIME_02); // Jane's
        // TIME_07: John's, no photo
        $imported = $this->importedResultWithPhoto();
        $galleryId = $this->create(self::JOHN, 'Album');

        $added = $this->add($galleryId, self::JOHN, [
            PuzzleSolvingTimeFixture::TIME_12,
            PuzzleSolvingTimeFixture::TIME_02,
            PuzzleSolvingTimeFixture::TIME_07,
            $imported,
            PuzzleSolvingTimeFixture::TIME_08,
            'not-a-uuid',
        ]);

        self::assertSame(2, $added->added);
        self::assertSame(3, $added->skipped, 'Jane\'s, the one without a photo, the imported one');
        self::assertSame([PuzzleSolvingTimeFixture::TIME_12, PuzzleSolvingTimeFixture::TIME_08], $this->items($galleryId), 'In the order given');

        $again = $this->add($galleryId, self::JOHN, [PuzzleSolvingTimeFixture::TIME_08]);
        self::assertSame(0, $again->added, 'Already there');
        self::assertSame(1, $again->skipped);

        // A member of the pair who did not track it may add it too (D3: tracker or member)
        $janesGallery = $this->create(self::JANE, 'Jane');
        self::assertSame(1, $this->add($janesGallery, self::JANE, [PuzzleSolvingTimeFixture::TIME_12])->added);

        // Somebody else's gallery is the one 404
        try {
            $this->add($galleryId, self::JANE, [PuzzleSolvingTimeFixture::TIME_02]);
            self::fail('Not hers');
        } catch (GalleryNotFound) {
        }
    }

    public function testNewGalleryTakesItsFirstFinishes(): void
    {
        $this->photo(PuzzleSolvingTimeFixture::TIME_08);
        $this->photo(PuzzleSolvingTimeFixture::TIME_06);
        $galleryId = Uuid::uuid7()->toString();

        $envelope = $this->bus()->dispatch(new CreateGallery($galleryId, self::JOHN, '  Holidays  ', '', GalleryVisibility::OnlyMe, resultIds: [PuzzleSolvingTimeFixture::TIME_06, PuzzleSolvingTimeFixture::TIME_02, PuzzleSolvingTimeFixture::TIME_08]));
        $added = $envelope->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(GalleryItemsAdded::class, $added);
        self::assertSame(2, $added->added);

        $gallery = $this->gallery($galleryId);
        self::assertSame('Holidays', $gallery['title']);
        self::assertNull($gallery['description']);
        self::assertSame([PuzzleSolvingTimeFixture::TIME_06, PuzzleSolvingTimeFixture::TIME_08], $this->items($galleryId));
    }

    public function testAGalleryHoldsAtMostMaxItems(): void
    {
        $this->photo(PuzzleSolvingTimeFixture::TIME_08);
        $galleryId = $this->create(self::JOHN, 'Album');
        $container = self::getContainer();
        $gallery = $container->get(GalleryRepository::class)->get($galleryId);
        $result = $container->get(PuzzleSolvingTimeRepository::class)->get(PuzzleSolvingTimeFixture::TIME_06);
        // A full gallery's items, as the appender is handed them (never persisted)
        $items = [];

        for ($i = 1; $i <= GalleryLimits::MAX_ITEMS; $i++) {
            $items[] = new GalleryItem(Uuid::uuid7(), $gallery, $result, $i, TestClock::now());
        }

        $this->expectException(GalleryFull::class);
        $container->get(GalleryItemsAppender::class)->append($gallery, $items, [PuzzleSolvingTimeFixture::TIME_08], TestClock::now());
    }

    public function testReorderRenumbersAndKeepsTheMissingOnesAtTheEnd(): void
    {
        foreach ([PuzzleSolvingTimeFixture::TIME_06, PuzzleSolvingTimeFixture::TIME_07, PuzzleSolvingTimeFixture::TIME_08, PuzzleSolvingTimeFixture::TIME_09] as $timeId) {
            $this->photo($timeId);
        }

        $galleryId = $this->create(self::JOHN, 'Album');
        $this->add($galleryId, self::JOHN, [PuzzleSolvingTimeFixture::TIME_06, PuzzleSolvingTimeFixture::TIME_07, PuzzleSolvingTimeFixture::TIME_08, PuzzleSolvingTimeFixture::TIME_09]);

        $this->bus()->dispatch(new ReorderGallery($galleryId, self::JOHN, [
            PuzzleSolvingTimeFixture::TIME_08,
            PuzzleSolvingTimeFixture::TIME_02, // not in it: ignored
            PuzzleSolvingTimeFixture::TIME_06,
        ]));

        self::assertSame([
            PuzzleSolvingTimeFixture::TIME_08,
            PuzzleSolvingTimeFixture::TIME_06,
            PuzzleSolvingTimeFixture::TIME_07,
            PuzzleSolvingTimeFixture::TIME_09,
        ], $this->items($galleryId));
        self::assertSame(['1', '2', '3', '4'], array_map(static fn (mixed $sort): string => is_scalar($sort) ? (string) $sort : '', $this->connection()->fetchFirstColumn('SELECT sort FROM gallery_item WHERE gallery_id = :id ORDER BY sort', ['id' => $galleryId])));
    }

    public function testTheCoverIsAnItemAndRemovingItFallsBackToTheFirst(): void
    {
        $this->photo(PuzzleSolvingTimeFixture::TIME_06);
        $this->photo(PuzzleSolvingTimeFixture::TIME_08);
        $galleryId = $this->create(self::JOHN, 'Album');
        $this->add($galleryId, self::JOHN, [PuzzleSolvingTimeFixture::TIME_06, PuzzleSolvingTimeFixture::TIME_08]);

        $this->bus()->dispatch(new PickGalleryCover($galleryId, self::JOHN, PuzzleSolvingTimeFixture::TIME_02));
        self::assertNull($this->gallery($galleryId)['cover_solving_time_id'], 'Not an item: nothing changes');

        $this->bus()->dispatch(new PickGalleryCover($galleryId, self::JOHN, PuzzleSolvingTimeFixture::TIME_08));
        self::assertSame(PuzzleSolvingTimeFixture::TIME_08, $this->gallery($galleryId)['cover_solving_time_id']);

        $this->bus()->dispatch(new RemoveResultFromGallery($galleryId, self::JOHN, PuzzleSolvingTimeFixture::TIME_08));
        self::assertNull($this->gallery($galleryId)['cover_solving_time_id']);
        self::assertSame([PuzzleSolvingTimeFixture::TIME_06], $this->items($galleryId));
        self::assertNotNull($this->connection()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_08]), 'The result keeps its photo');

        // A second tap changes nothing
        $this->bus()->dispatch(new RemoveResultFromGallery($galleryId, self::JOHN, PuzzleSolvingTimeFixture::TIME_08));
        self::assertSame([PuzzleSolvingTimeFixture::TIME_06], $this->items($galleryId));
    }

    public function testEnteringTheLinkTakesANewTokenUnlessTheOldOneIsAskedForRightAfterAStop(): void
    {
        $galleryId = $this->create(self::JOHN, 'Album');
        $created = $this->gallery($galleryId)['share_token'];

        $this->bus()->dispatch(new ChangeGalleryVisibility($galleryId, self::JOHN, GalleryVisibility::Link));
        $first = $this->gallery($galleryId)['share_token'];
        self::assertNotSame($created, $first, 'A token never shown as a link is never silently turned into one');

        $this->bus()->dispatch(new ChangeGalleryVisibility($galleryId, self::JOHN, GalleryVisibility::Link));
        self::assertSame($first, $this->gallery($galleryId)['share_token'], 'Shared already: a second tap keeps the link');

        $this->bus()->dispatch(new ChangeGalleryVisibility($galleryId, self::JOHN, GalleryVisibility::OnlyMe));
        $stopped = $this->gallery($galleryId);
        self::assertSame('only_me', $stopped['visibility']);
        self::assertNotNull($stopped['link_stopped_at']);

        $this->bus()->dispatch(new ChangeGalleryVisibility($galleryId, self::JOHN, GalleryVisibility::Link, reuseOldLink: true));
        self::assertSame($first, $this->gallery($galleryId)['share_token'], '"Use the old link again"');

        $this->bus()->dispatch(new ChangeGalleryVisibility($galleryId, self::JOHN, GalleryVisibility::OnlyMe));
        $this->bus()->dispatch(new ChangeGalleryVisibility($galleryId, self::JOHN, GalleryVisibility::Link));
        $second = $this->gallery($galleryId)['share_token'];
        self::assertNotSame($first, $second, 'Share again = a new link');

        $this->bus()->dispatch(new ResetGalleryLink($galleryId, self::JOHN));
        self::assertNotSame($second, $this->gallery($galleryId)['share_token'], 'Reset = a new link');
    }

    public function testAPausedLinkIsConfirmedWithItsOwnToken(): void
    {
        $galleryId = $this->create(self::JOHN, 'Album');
        $this->bus()->dispatch(new ChangeGalleryVisibility($galleryId, self::JOHN, GalleryVisibility::Link));
        $token = $this->gallery($galleryId)['share_token'];
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::JOHN]);
        self::getContainer()->get('doctrine')->getManager()->clear();

        try {
            $this->bus()->dispatch(new ChangeGalleryVisibility($galleryId, self::JOHN, GalleryVisibility::Link));
            self::fail('Paused: the warning first');
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(PrivateOwnerMustConfirmLink::class, $exception->getPrevious());
        }

        $this->bus()->dispatch(new ChangeGalleryVisibility($galleryId, self::JOHN, GalleryVisibility::Link, privateOwnerConfirmed: true));
        $gallery = $this->gallery($galleryId);
        self::assertSame($token, $gallery['share_token']);
        self::assertTrue($gallery['link_shared_while_private']);
    }

    public function testEditAndDeleteAreTheOwnersOnlyAndThePhotoWallIsNoAlbum(): void
    {
        $this->photo(PuzzleSolvingTimeFixture::TIME_08);
        $galleryId = $this->create(self::JOHN, 'Album');
        $this->add($galleryId, self::JOHN, [PuzzleSolvingTimeFixture::TIME_08]);

        $this->bus()->dispatch(new EditGallery($galleryId, self::JOHN, 'Renamed', "Two\nlines"));
        $gallery = $this->gallery($galleryId);
        self::assertSame('Renamed', $gallery['title']);
        self::assertSame("Two\nlines", $gallery['description']);

        try {
            $this->bus()->dispatch(new EditGallery($galleryId, self::JANE, 'Hers', null));
            self::fail('Not hers');
        } catch (GalleryNotFound) {
        }

        try {
            $this->bus()->dispatch(new DeleteGallery($galleryId, self::JANE));
            self::fail('Not hers');
        } catch (GalleryNotFound) {
        }

        $this->bus()->dispatch(new DeleteGallery($galleryId, self::JOHN));
        self::assertFalse($this->connection()->fetchOne('SELECT 1 FROM gallery WHERE id = :id', ['id' => $galleryId]));
        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM gallery_item WHERE gallery_id = :id', ['id' => $galleryId]));
        self::assertNotNull($this->connection()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_08]));

        // The photo wall has its own messages
        $wallId = Uuid::uuid7()->toString();
        $this->connection()->executeStatement(
            "INSERT INTO gallery (id, owner_id, source, visibility, share_token, link_shared_while_private, created_at, updated_at) VALUES (:id, :owner, 'photo_wall', 'link', :token, false, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => $wallId, 'owner' => self::JOHN, 'token' => 'WaLLtoken1234567890abc'],
        );

        try {
            $this->bus()->dispatch(new DeleteGallery($wallId, self::JOHN));
            self::fail('The photo wall is no album');
        } catch (GalleryNotFound) {
        }
    }

    public function testDeletingAResultTakesItsItemOut(): void
    {
        $this->photo(PuzzleSolvingTimeFixture::TIME_08);
        $this->photo(PuzzleSolvingTimeFixture::TIME_06);
        $galleryId = $this->create(self::JOHN, 'Album');
        $this->add($galleryId, self::JOHN, [PuzzleSolvingTimeFixture::TIME_08, PuzzleSolvingTimeFixture::TIME_06]);

        // The foreign key cascades (schema of G0): whatever deletes the result
        $this->connection()->executeStatement('DELETE FROM puzzle_solving_time WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_08]);

        self::assertSame([PuzzleSolvingTimeFixture::TIME_06], $this->items($galleryId));
    }

    private function create(string $ownerId, string $title, GalleryVisibility $visibility = GalleryVisibility::OnlyMe, bool $privateOwnerConfirmed = false): string
    {
        $galleryId = Uuid::uuid7()->toString();
        $this->bus()->dispatch(new CreateGallery($galleryId, $ownerId, $title, null, $visibility, $privateOwnerConfirmed));

        return $galleryId;
    }

    /**
     * @param list<string> $resultIds
     */
    private function add(string $galleryId, string $ownerId, array $resultIds): GalleryItemsAdded
    {
        $added = $this->bus()->dispatch(new AddResultsToGallery($galleryId, $ownerId, $resultIds))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(GalleryItemsAdded::class, $added);

        return $added;
    }

    /**
     * @return list<string>
     */
    private function items(string $galleryId): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection()->fetchFirstColumn('SELECT puzzle_solving_time_id FROM gallery_item WHERE gallery_id = :id ORDER BY sort, added_at', ['id' => $galleryId]);

        return $ids;
    }

    /**
     * @return array{visibility: string, share_token: string, link_stopped_at: null|string, link_shared_while_private: bool, title: null|string, description: null|string, cover_solving_time_id: null|string}
     */
    private function gallery(string $galleryId): array
    {
        /** @var false|array{visibility: string, share_token: string, link_stopped_at: null|string, link_shared_while_private: bool, title: null|string, description: null|string, cover_solving_time_id: null|string} $row */
        $row = $this->connection()->fetchAssociative('SELECT visibility, share_token, link_stopped_at, link_shared_while_private, title, description, cover_solving_time_id FROM gallery WHERE id = :id', ['id' => $galleryId]);
        self::assertIsArray($row);

        return $row;
    }

    private function albums(string $ownerId): int
    {
        $count = $this->connection()->fetchOne("SELECT COUNT(*) FROM gallery WHERE owner_id = :id AND source = 'album'", ['id' => $ownerId]);
        assert(is_int($count) || is_string($count));

        return (int) $count;
    }

    private function photo(string $timeId): void
    {
        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/test/' . $timeId . '.jpg', 'id' => $timeId]);
    }

    private function importedResultWithPhoto(): string
    {
        // Imported results never have photos of their own; one that somehow has is still never an item
        $timeId = PuzzleSolvingTimeFixture::TIME_09;
        $this->photo($timeId);
        $this->connection()->executeStatement("UPDATE puzzle_solving_time SET created_via = 'event_import' WHERE id = :id", ['id' => $timeId]);

        return $timeId;
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
