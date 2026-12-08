<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Imagick;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\EventPhotoLimitReached;
use SpeedPuzzling\Web\Exceptions\EventPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\EventPhotoRejected;
use SpeedPuzzling\Web\Exceptions\EventPhotoRightsNotConfirmed;
use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Exceptions\EventPhotoUploadNotFound;
use SpeedPuzzling\Web\Message\AddEventPhoto;
use SpeedPuzzling\Web\Message\DeleteEventPhoto;
use SpeedPuzzling\Web\Message\DeleteEventPhotoFiles;
use SpeedPuzzling\Web\Message\ReorderOfficialEventPhotos;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventPhotos;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosHold;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\EventPhotoSeeding;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\ImagesWithMetadata;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use SpeedPuzzling\Web\Value\EventPhotoLimits;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Official event photos (docs/features/galleries.md §4.2, §4.4, E2): AddEventPhoto → RecordEventPhoto, DeleteEventPhoto,
 * ReorderOfficialEventPhotos. WJPC 2024 has no maintainers: the admin is its team; the Results Cup's organiser is
 * PLAYER_WITH_STRIPE (not an admin), PLAYER_REGULAR is nobody of it.
 */
final class OfficialEventPhotoHandlersTest extends KernelTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_WJPC_2024;
    private const string TEAM = PlayerFixture::PLAYER_ADMIN;

    public function testTheTeamAddsAPhotoStoredAsAPlainJpegAndTheUploadIsLetGo(): void
    {
        self::bootKernel();
        $token = $this->stashed(self::TEAM, ImagesWithMetadata::jpeg(640, 480, orientation: 6));
        $photoId = Uuid::uuid7()->toString();

        $this->dispatch(new AddEventPhoto($photoId, self::EVENT, self::TEAM, EventPhotoKind::Official, $token, rightsConfirmed: true));

        /** @var array{kind: string, official_uploader_id: string, community_uploader_id: null|string, path: string, sort: int, held_for_reveal: bool, rights_confirmed_at: null|string} $row */
        $row = $this->connection()->fetchAssociative('SELECT kind, official_uploader_id, community_uploader_id, path, sort, held_for_reveal, rights_confirmed_at FROM event_photo WHERE id = :id', ['id' => $photoId]);
        self::assertSame('official', $row['kind']);
        self::assertSame(self::TEAM, $row['official_uploader_id']);
        self::assertNull($row['community_uploader_id']);
        self::assertSame(1, $row['sort']);
        self::assertFalse($row['held_for_reveal'], 'No round of WJPC keeps a picture back');
        self::assertNotNull($row['rights_confirmed_at']);
        self::assertTrue(EventPhotoLimits::isEventPhotoPath($row['path']));
        self::assertStringStartsWith('competitions/' . self::EVENT . '/photos/', $row['path']);
        self::assertStringNotContainsString(self::TEAM, $row['path'], 'No player id in a path');

        $this->assertPlainJpeg($this->filesystem()->read($row['path']));
        // Turned upright (EXIF orientation 6: 640×480 stored sideways)
        $stored = new Imagick();
        $stored->readImageBlob($this->filesystem()->read($row['path']));
        self::assertSame([480, 640], [$stored->getImageWidth(), $stored->getImageHeight()]);

        self::assertNull(self::getContainer()->get(PhotoStash::class)->restore($token, self::TEAM), 'The upload is let go at once');

        // The next one goes after it
        $second = Uuid::uuid7()->toString();
        $this->dispatch(new AddEventPhoto($second, self::EVENT, self::TEAM, EventPhotoKind::Official, $this->stashed(self::TEAM, ExifPhotos::jpeg(64, 48, null)), rightsConfirmed: true));
        self::assertSame(2, $this->connection()->fetchOne('SELECT sort FROM event_photo WHERE id = :id', ['id' => $second]));
    }

    /**
     * Whatever comes in, what is stored is one frame of JPEG with nothing in it but the picture (§4.2, review #6):
     * optimize() would keep a fitting multi-frame file and its metadata as it is.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function inputs(): iterable
    {
        $exifJpeg = ImagesWithMetadata::jpeg(320, 240);

        yield 'JPEG with GPS, camera and a comment' => [$exifJpeg, 'photo.jpg', 'image/jpeg'];
        // A phone's MPO: two JPEG frames one after the other, each with its EXIF
        yield 'MPO-like multi-frame JPEG' => [$exifJpeg . ImagesWithMetadata::jpeg(320, 240), 'photo.jpg', 'image/jpeg'];
        yield 'PNG with an eXIf chunk' => [ImagesWithMetadata::png(320, 240), 'photo.png', 'image/png'];
        yield 'WebP with an EXIF chunk' => [ImagesWithMetadata::losslessWebp(320, 240), 'photo.webp', 'image/webp'];
        yield 'HEIC' => [self::heic(), 'photo.heic', 'image/heic'];
        yield 'animated WebP' => [self::animatedWebp(), 'photo.webp', 'image/webp'];
    }

    #[DataProvider('inputs')]
    public function testEveryStoredFileIsOneFrameOfJpegWithoutMetadata(string $bytes, string $name, string $mime): void
    {
        self::bootKernel();
        $photoId = Uuid::uuid7()->toString();

        $this->dispatch(new AddEventPhoto($photoId, self::EVENT, self::TEAM, EventPhotoKind::Official, $this->stashed(self::TEAM, $bytes, $name, $mime), rightsConfirmed: true));

        $this->assertPlainJpeg($this->filesystem()->read(EventPhotoSeeding::pathOf($this->connection(), $photoId)));
    }

    public function testAFileThatIsNoPictureIsRefusedAndNothingIsStored(): void
    {
        self::bootKernel();
        $token = $this->stashed(self::TEAM, 'just some text, no picture', 'photo.jpg', 'image/jpeg');

        $this->assertRefused(new AddEventPhoto(Uuid::uuid7()->toString(), self::EVENT, self::TEAM, EventPhotoKind::Official, $token, rightsConfirmed: true), EventPhotoRejected::class);

        self::assertSame(0, $this->photos());
        self::assertSame([], $this->storedObjects());
        self::assertNull(self::getContainer()->get(PhotoStash::class)->restore($token, self::TEAM), 'Nothing it can become - let go');
    }

    public function testOnlyTheTeamAddsAndOnlyWithTheRightsConfirmed(): void
    {
        self::bootKernel();

        // Not the team: refused, the upload let go
        $token = $this->stashed(PlayerFixture::PLAYER_REGULAR, ExifPhotos::jpeg(64, 48, null));
        $this->assertRefused(new AddEventPhoto(Uuid::uuid7()->toString(), self::EVENT, PlayerFixture::PLAYER_REGULAR, EventPhotoKind::Official, $token, rightsConfirmed: true), EventPhotosNotManageable::class);
        self::assertNull(self::getContainer()->get(PhotoStash::class)->restore($token, PlayerFixture::PLAYER_REGULAR));

        // A team that is no admin: the Results Cup's organiser
        $organiser = PlayerFixture::PLAYER_WITH_STRIPE;
        $this->dispatch(new AddEventPhoto(Uuid::uuid7()->toString(), OfficialResultsFixture::COMPETITION_RESULTS_CUP, $organiser, EventPhotoKind::Official, $this->stashed($organiser, ExifPhotos::jpeg(64, 48, null)), rightsConfirmed: true));
        self::assertSame(1, $this->photos(OfficialResultsFixture::COMPETITION_RESULTS_CUP));

        // Rights not confirmed: refused, the upload kept (ticking the box and sending it again works)
        $token = $this->stashed(self::TEAM, ExifPhotos::jpeg(64, 48, null));
        $this->assertRefused(new AddEventPhoto(Uuid::uuid7()->toString(), self::EVENT, self::TEAM, EventPhotoKind::Official, $token, rightsConfirmed: false), EventPhotoRightsNotConfirmed::class);
        self::assertNotNull(self::getContainer()->get(PhotoStash::class)->restore($token, self::TEAM));

        // Somebody else's upload is not found for this player
        $this->assertRefused(new AddEventPhoto(Uuid::uuid7()->toString(), self::EVENT, self::TEAM, EventPhotoKind::Official, $this->stashed(PlayerFixture::PLAYER_REGULAR, ExifPhotos::jpeg(64, 48, null)), rightsConfirmed: true), EventPhotoUploadNotFound::class);

        // Community uploads come with E3
        $this->assertRefused(new AddEventPhoto(Uuid::uuid7()->toString(), self::EVENT, self::TEAM, EventPhotoKind::Community, $this->stashed(self::TEAM, ExifPhotos::jpeg(64, 48, null)), rightsConfirmed: true), EventPhotosNotManageable::class);

        self::assertSame(0, $this->photos());
    }

    public function testTheCapRefusesThe501stAndAFailedRecordDeletesTheObjectItWrote(): void
    {
        self::bootKernel();
        $this->connection()->executeStatement(
            "INSERT INTO event_photo (id, competition_id, kind, official_uploader_id, path, sort, rights_confirmed_at, created_at, held_for_reveal)
             SELECT gen_uuid_v7(), :event, 'official', :team, 'competitions/' || :event || '/photos/' || gen_uuid_v7() || '.jpg', n, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ", false
             FROM generate_series(1, :count) n",
            ['event' => self::EVENT, 'team' => self::TEAM, 'count' => EventPhotoLimits::OFFICIAL_PER_EVENT - 1],
        );

        // The 500th fits
        $last = Uuid::uuid7()->toString();
        $this->dispatch(new AddEventPhoto($last, self::EVENT, self::TEAM, EventPhotoKind::Official, $this->stashed(self::TEAM, ExifPhotos::jpeg(64, 48, null)), rightsConfirmed: true));
        self::assertSame(EventPhotoLimits::OFFICIAL_PER_EVENT, $this->photos());

        // The 501st is refused before anything is read or stored, its upload let go
        $token = $this->stashed(self::TEAM, ExifPhotos::jpeg(64, 48, null));
        $this->assertRefused(new AddEventPhoto(Uuid::uuid7()->toString(), self::EVENT, self::TEAM, EventPhotoKind::Official, $token, rightsConfirmed: true), EventPhotoLimitReached::class);
        self::assertNull(self::getContainer()->get(PhotoStash::class)->restore($token, self::TEAM));
        self::assertCount(1, $this->storedObjects());

        // A record that fails after the object was written (here: the database refuses the row) leaves no object behind
        $this->connection()->executeStatement('DELETE FROM event_photo WHERE competition_id = :event AND id <> :last', ['event' => self::EVENT, 'last' => $last]);
        $this->connection()->executeStatement("ALTER TABLE event_photo ADD CONSTRAINT test_refuses_this_event CHECK (competition_id <> '" . self::EVENT . "') NOT VALID");
        $before = $this->storedObjects();
        $token = $this->stashed(self::TEAM, ExifPhotos::jpeg(64, 48, null));

        try {
            $this->dispatch(new AddEventPhoto(Uuid::uuid7()->toString(), self::EVENT, self::TEAM, EventPhotoKind::Official, $token, rightsConfirmed: true));
            self::fail('The refused row was expected to fail');
        } catch (HandlerFailedException) {
        }

        self::assertSame($before, $this->storedObjects(), 'The object it wrote was deleted again');
        self::assertNotNull(self::getContainer()->get(PhotoStash::class)->restore($token, self::TEAM), 'Not stored: the upload is kept for "Try again"');
    }

    /**
     * The browser makes a photo's id once and sends it with every attach of it: an attach sent again after its answer got
     * lost (the first one stored it) is "added" again - one row, one object, the upload let go - also for the photo that
     * filled the event and for a fresh upload of the same photo. An id that is another photo's is refused, never written.
     */
    public function testAnAttachSentAgainIsTheSamePhoto(): void
    {
        self::bootKernel();
        $this->connection()->executeStatement(
            "INSERT INTO event_photo (id, competition_id, kind, official_uploader_id, path, sort, rights_confirmed_at, created_at, held_for_reveal)
             SELECT gen_uuid_v7(), :event, 'official', :team, 'competitions/' || :event || '/photos/' || gen_uuid_v7() || '.jpg', n, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ", false
             FROM generate_series(1, :count) n",
            ['event' => self::EVENT, 'team' => self::TEAM, 'count' => EventPhotoLimits::OFFICIAL_PER_EVENT - 1],
        );

        // The 500th photo - the event is full now
        $photoId = Uuid::uuid7()->toString();
        $token = $this->stashed(self::TEAM, ExifPhotos::jpeg(64, 48, null));
        $this->dispatch(new AddEventPhoto($photoId, self::EVENT, self::TEAM, EventPhotoKind::Official, $token, rightsConfirmed: true));
        $objects = $this->storedObjects();
        self::assertCount(1, $objects);

        // Its answer got lost: the same attach again - added, not "the event is full", not "gone"
        $this->dispatch(new AddEventPhoto($photoId, self::EVENT, self::TEAM, EventPhotoKind::Official, $token, rightsConfirmed: true));

        // The photo uploaded anew under its same id: added already, the new upload let go
        $again = $this->stashed(self::TEAM, ExifPhotos::jpeg(64, 48, null));
        $this->dispatch(new AddEventPhoto($photoId, self::EVENT, self::TEAM, EventPhotoKind::Official, $again, rightsConfirmed: true));
        self::assertNull(self::getContainer()->get(PhotoStash::class)->restore($again, self::TEAM));

        self::assertSame(EventPhotoLimits::OFFICIAL_PER_EVENT, $this->photos());
        self::assertSame($objects, $this->storedObjects(), 'Nothing stored twice');

        // Another event's photo id (a forged request): refused before anything is stored, the upload let go
        $organiser = PlayerFixture::PLAYER_WITH_STRIPE;
        $theirs = Uuid::uuid7()->toString();
        $this->dispatch(new AddEventPhoto($theirs, OfficialResultsFixture::COMPETITION_RESULTS_CUP, $organiser, EventPhotoKind::Official, $this->stashed($organiser, ExifPhotos::jpeg(64, 48, null)), rightsConfirmed: true));
        $this->connection()->executeStatement('DELETE FROM event_photo WHERE competition_id = :event AND id <> :photo', ['event' => self::EVENT, 'photo' => $photoId]);
        $before = $this->storedObjects();
        $forged = $this->stashed(self::TEAM, ExifPhotos::jpeg(64, 48, null));
        $this->assertRefused(new AddEventPhoto($theirs, self::EVENT, self::TEAM, EventPhotoKind::Official, $forged, rightsConfirmed: true), EventPhotoUploadNotFound::class);
        self::assertSame($before, $this->storedObjects());
        self::assertNull(self::getContainer()->get(PhotoStash::class)->restore($forged, self::TEAM));
        self::assertSame(1, $this->photos());
        self::assertSame(1, $this->photos(OfficialResultsFixture::COMPETITION_RESULTS_CUP));
    }

    /**
     * §10.3 E2 acceptance: an organiser's 120 photos in one go - every one attached right after its upload lets the stash
     * go, so it never holds more than the few running uploads (PhotoStash::MAX_PER_PLAYER would evict the oldest)
     */
    public function testAHundredAndTwentyPhotosInOneGoNeverFillTheStash(): void
    {
        self::bootKernel();
        $photo = ExifPhotos::jpeg(32, 24, null);
        $tokens = [];

        for ($n = 1; $n <= 120; $n++) {
            // Three uploads running side by side, each attached the moment it is up (event_photos_upload_controller.js)
            $tokens[] = $this->stashed(self::TEAM, $photo);

            if (count($tokens) === 3 || $n === 120) {
                foreach ($tokens as $token) {
                    self::assertLessThanOrEqual(3, $this->stashEntries(self::TEAM));
                    $this->dispatch(new AddEventPhoto(Uuid::uuid7()->toString(), self::EVENT, self::TEAM, EventPhotoKind::Official, $token, rightsConfirmed: true));
                }

                $tokens = [];
            }
        }

        self::assertSame(120, $this->photos());
        self::assertSame(0, $this->stashEntries(self::TEAM));
        self::assertSame(range(1, 120), array_map(static fn (mixed $sort): int => is_numeric($sort) ? (int) $sort : -1, $this->connection()->fetchFirstColumn('SELECT sort FROM event_photo WHERE competition_id = :event ORDER BY sort', ['event' => self::EVENT])));
    }

    /**
     * @return iterable<string, array{'manual'|'scheduled'|'unboxed'}>
     */
    public static function holdKinds(): iterable
    {
        yield 'a manual reveal not made yet' => ['manual'];
        yield 'a secret revealed at a moment ahead' => ['scheduled'];
        yield 'an unboxed round before its first publish' => ['unboxed'];
    }

    /**
     * §3.3 / D16: uploaded while a round keeps a puzzle's picture back = held - the team sees it, marked; nobody else, in
     * no count, no tab, no hasPhotos, no card - until the reveal (an unboxed round: its first publish), with nothing
     * written then
     *
     * @param 'manual'|'scheduled'|'unboxed' $kind
     */
    #[DataProvider('holdKinds')]
    public function testAPhotoUploadedWhileARoundKeepsAPictureBackWaitsForTheReveal(string $kind): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $roundPuzzle = EventPhotoSeeding::keepAPictureBack($connection, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, PuzzleFixture::PUZZLE_1000_03, $kind);
        $photoId = Uuid::uuid7()->toString();

        $this->dispatch(new AddEventPhoto($photoId, self::EVENT, self::TEAM, EventPhotoKind::Official, $this->stashed(self::TEAM, ExifPhotos::jpeg(64, 48, null)), rightsConfirmed: true));
        self::assertTrue($connection->fetchOne('SELECT held_for_reveal FROM event_photo WHERE id = :id', ['id' => $photoId]));

        $photos = self::getContainer()->get(GetEventPhotos::class);
        $events = self::getContainer()->get(GetCompetitionEvents::class);
        $path = EventPhotoSeeding::pathOf($connection, $photoId);

        // The team: listed, marked; counted for it, not for everybody
        $team = $photos->summary(self::EVENT, team: true);
        self::assertSame([1, 1, 0, []], [$team->official, $team->heldOfficial, $team->officialForEverybody, $team->officialCovers]);
        $listed = $photos->official(self::EVENT, true, 30, 0);
        self::assertCount(1, $listed);
        self::assertTrue($listed[0]->held);

        // Anybody else: nothing at all
        $others = $photos->summary(self::EVENT, team: false);
        self::assertSame([0, 0], [$others->official, $others->heldOfficial]);
        self::assertSame([], $photos->official(self::EVENT, false, 30, 0));
        self::assertNotContains($path, (array) $photos->cardFacts(self::EVENT)?->covers);
        self::assertFalse($events->byId(self::EVENT, withPhotos: true)->hasPhotos);

        // The team's line names the round, and how it lets the pictures out
        self::assertSame(
            [['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, 'name' => 'Qualification Round', 'unboxed' => $kind === 'unboxed']],
            self::getContainer()->get(EventPhotosHold::class)->holdingRounds(self::EVENT),
        );

        // Revealed (an unboxed round: published): everybody sees it - nothing was written
        if ($kind === 'unboxed') {
            EventPhotoSeeding::publishResults($connection, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        } else {
            EventPhotoSeeding::reveal($connection, $roundPuzzle);
        }

        $others = $photos->summary(self::EVENT, team: false);
        self::assertSame([1, 1, [$path]], [$others->official, $others->officialForEverybody, $others->officialCovers]);
        self::assertFalse($photos->official(self::EVENT, true, 30, 0)[0]->held, 'No mark any more');
        self::assertSame([$path], $photos->cardFacts(self::EVENT)?->covers);
        self::assertTrue($events->byId(self::EVENT, withPhotos: true)->hasPhotos);
        self::assertTrue($connection->fetchOne('SELECT held_for_reveal FROM event_photo WHERE id = :id', ['id' => $photoId]), 'Never written again');
    }

    public function testAPhotoUploadedBeforeASecretRoundIsAddedIsNeverPulledBack(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $photoId = Uuid::uuid7()->toString();
        $this->dispatch(new AddEventPhoto($photoId, self::EVENT, self::TEAM, EventPhotoKind::Official, $this->stashed(self::TEAM, ExifPhotos::jpeg(64, 48, null)), rightsConfirmed: true));

        EventPhotoSeeding::keepAPictureBack($connection, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, PuzzleFixture::PUZZLE_1000_03);

        self::assertSame(1, self::getContainer()->get(GetEventPhotos::class)->summary(self::EVENT, team: false)->official);
    }

    public function testTheTeamDeletesAPhotoAndItsObjectGoesOnceCommitted(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $photoId = Uuid::uuid7()->toString();
        $this->dispatch(new AddEventPhoto($photoId, self::EVENT, self::TEAM, EventPhotoKind::Official, $this->stashed(self::TEAM, ExifPhotos::jpeg(64, 48, null)), rightsConfirmed: true));
        $path = EventPhotoSeeding::pathOf($connection, $photoId);

        $this->assertRefused(new DeleteEventPhoto($photoId, PlayerFixture::PLAYER_REGULAR), EventPhotosNotManageable::class);
        self::assertSame(1, $this->photos());

        $this->dispatch(new DeleteEventPhoto($photoId, self::TEAM));
        self::assertSame(0, $this->photos());

        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $queued = array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent()),
            static fn (object $message): bool => $message instanceof DeleteEventPhotoFiles,
        ));
        self::assertCount(1, $queued);
        self::assertSame([$path], $queued[0]->paths);

        $this->assertRefused(new DeleteEventPhoto($photoId, self::TEAM), EventPhotoNotFound::class);
    }

    public function testTheTeamArrangesOnePageAndTheOthersKeepTheirPlaces(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $ids = [];

        foreach (range(1, 5) as $sort) {
            $ids[] = EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, $sort);
        }

        [$a, $b, $c, $d, $e] = $ids;

        // A page of b, c, d arranged as d, b, c - and an unknown id, a repeated one
        $this->dispatch(new ReorderOfficialEventPhotos(self::EVENT, self::TEAM, [$d, $b, Uuid::uuid7()->toString(), $c, $d]));
        self::assertSame([$a, $d, $b, $c, $e], $this->order());

        // Gaps (a deleted photo) are numbered 1..n again
        $connection->executeStatement('DELETE FROM event_photo WHERE id = :id', ['id' => $a]);
        $this->dispatch(new ReorderOfficialEventPhotos(self::EVENT, self::TEAM, [$e, $d]));
        self::assertSame([$e, $b, $c, $d], $this->order());
        self::assertSame([1, 2, 3, 4], array_map(static fn (mixed $sort): int => is_numeric($sort) ? (int) $sort : -1, $connection->fetchFirstColumn('SELECT sort FROM event_photo WHERE competition_id = :event ORDER BY sort', ['event' => self::EVENT])));

        $this->assertRefused(new ReorderOfficialEventPhotos(self::EVENT, PlayerFixture::PLAYER_REGULAR, [$b, $e]), EventPhotosNotManageable::class);
        self::assertSame([$e, $b, $c, $d], $this->order());
    }

    private function assertPlainJpeg(string $bytes): void
    {
        self::assertStringStartsWith("\xFF\xD8\xFF", $bytes);
        self::assertSame(1, substr_count($bytes, "\xFF\xD8\xFF"), 'One frame, no embedded thumbnail');
        self::assertStringNotContainsString('Exif', $bytes);
        self::assertStringNotContainsString(ImagesWithMetadata::CAMERA, $bytes);
        self::assertStringNotContainsString('taken at home', $bytes);
        self::assertStringNotContainsString('http://ns.adobe.com/xap', $bytes, 'No XMP');

        $imagick = new Imagick();
        $imagick->readImageBlob($bytes);
        self::assertSame('JPEG', $imagick->getImageFormat());
        self::assertSame(1, $imagick->getNumberImages());
        self::assertLessThanOrEqual(2000, max($imagick->getImageWidth(), $imagick->getImageHeight()));
    }

    private static function heic(): string
    {
        $heic = new Imagick();
        $heic->newImage(320, 240, 'red');
        $heic->setImageFormat('heic');

        return $heic->getImageBlob();
    }

    private static function animatedWebp(): string
    {
        $animation = new Imagick();

        foreach (['red', 'blue', 'green'] as $colour) {
            $frame = new Imagick();
            $frame->newImage(120, 90, $colour);
            $frame->setImageFormat('webp');
            $frame->setImageDelay(20);
            $animation->addImage($frame);
        }

        $animation->setFormat('webp');
        $blob = $animation->getImagesBlob();
        $read = new Imagick();
        $read->readImageBlob($blob);
        self::assertGreaterThan(1, $read->getNumberImages(), 'An animation - or the case proves nothing');

        return $blob;
    }

    private function stashed(string $playerId, string $bytes, string $name = 'photo.jpg', string $mime = 'image/jpeg'): string
    {
        return EventPhotoSeeding::stashed(self::getContainer(), $playerId, $bytes, $name, $mime);
    }

    /**
     * @return list<string>
     */
    private function order(): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection()->fetchFirstColumn('SELECT id FROM event_photo WHERE competition_id = :event ORDER BY sort, created_at', ['event' => self::EVENT]);

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function storedObjects(): array
    {
        $paths = [];

        foreach ($this->filesystem()->listContents('competitions', true) as $item) {
            if ($item->isFile() && EventPhotoLimits::isEventPhotoPath($item->path())) {
                $paths[] = $item->path();
            }
        }

        sort($paths);

        return $paths;
    }

    private function photos(string $competitionId = self::EVENT): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM event_photo WHERE competition_id = :event', ['event' => $competitionId]);
        self::assertIsInt($count);

        return $count;
    }

    private function stashEntries(string $playerId): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM photo_stash_entry WHERE player_id = :player', ['player' => $playerId]);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    private function assertRefused(object $message, string $expected): void
    {
        try {
            $this->dispatch($message);
        } catch (\Throwable $exception) {
            if ($exception instanceof HandlerFailedException) {
                $exception = $exception->getWrappedExceptions()[0] ?? $exception;
            }

            self::assertInstanceOf($expected, $exception);

            return;
        }

        self::fail("{$expected} was expected");
    }

    private function dispatch(object $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    private function filesystem(): Filesystem
    {
        return self::getContainer()->get(Filesystem::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
