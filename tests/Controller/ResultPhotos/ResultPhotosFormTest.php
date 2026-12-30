<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultPhotos;

use Doctrine\DBAL\Connection;
use Imagick;
use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Message\StoreResultPhotos;
use SpeedPuzzling\Web\Query\GetExportableSolvingTimes;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Results\ResultPhotosOutcome;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * docs/features/result-photos.md, phase 1 - up to 5 photos per result in the add/edit-time form, still the owner's
 * only. The browser's background upload is played by writing the photo where the presigned URL points.
 */
final class ResultPhotosFormTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use OverridesFeatureFlagEnv;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function testTheAddFormShowsThePhotoRow(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $this->assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('[data-controller="result-photos"]'));
        $input = $crawler->filter('input[name="puzzle_add_form[finishedPuzzlesPhoto]"]');
        self::assertSame('image/*', $input->attr('accept'));
        self::assertNotNull($input->attr('multiple'));
        // "Take photo" for Chrome on Android, whose photo picker for image/* has no camera (the script shows it there):
        // the camera straight away, never sent itself
        $camera = $crawler->filter('[data-result-photos-target="cameraInput"]');
        self::assertCount(1, $camera);
        self::assertSame('image/*', $camera->attr('accept'));
        self::assertSame('environment', $camera->attr('capture'));
        self::assertNull($camera->attr('name'));
        self::assertNull($camera->attr('multiple'));
        self::assertSame('false', $crawler->filter('[data-controller="result-photos"]')->attr('data-result-photos-camera-value'));
        // The row's inputs are written by the script only - without it the form saves one photo, as before
        self::assertCount(0, $crawler->filter('input[name="result_photos_present"]'));
    }

    /**
     * In the Android app `accept="image/*"` makes Hotwire 1.4.1 offer a camera that fails silently while the app has no
     * CAMERA permission (Android refuses the capture) - the app keeps its file picker; a shell whose camera works
     * (`photo-camera`, PhotoCamera.kt) gets the "Take photo" tile beside it; iOS gets Take Photo in its own menu
     */
    public function testTheAndroidAppKeepsItsFilePicker(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 16) MySpeedPuzzling Android/1.3.1; build/1300; Hotwire Native Android; bridge-components: []']);
        $input = $crawler->filter('input[name="puzzle_add_form[finishedPuzzlesPhoto]"]');
        self::assertNull($input->attr('accept'));
        self::assertNotNull($input->attr('multiple'));
        // An older binary: its camera would fail - no "Take photo"
        self::assertCount(0, $crawler->filter('[data-result-photos-target="cameraInput"]'));

        $crawler = $browser->request('GET', '/en/puzzle-add', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 16) MySpeedPuzzling Android/1.4.0; build/1400; Hotwire Native Android; bridge-components: [button photo-camera]']);
        $input = $crawler->filter('input[name="puzzle_add_form[finishedPuzzlesPhoto]"]');
        self::assertNull($input->attr('accept'));
        self::assertNotNull($input->attr('multiple'));
        $camera = $crawler->filter('[data-result-photos-target="cameraInput"]');
        self::assertCount(1, $camera);
        self::assertSame('image/*', $camera->attr('accept'));
        self::assertSame('environment', $camera->attr('capture'));
        self::assertNull($camera->attr('name'));
        self::assertSame('true', $crawler->filter('[data-controller="result-photos"]')->attr('data-result-photos-camera-value'));

        $crawler = $browser->request('GET', '/en/puzzle-add', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.3.1; build/1300; Hotwire Native iOS; bridge-components: [photo-camera]']);
        self::assertSame('image/*', $crawler->filter('input[name="puzzle_add_form[finishedPuzzlesPhoto]"]')->attr('accept'));
        self::assertCount(1, $crawler->filter('[data-controller="result-photos"] .result-photos-add .bi-camera'));
        self::assertCount(0, $crawler->filter('[data-result-photos-target="cameraInput"]'));
    }

    public function testTheKillSwitchShowsTheSinglePhotoFieldAndIgnoresTheRow(): void
    {
        $this->overrideFeatureFlagEnv('RESULT_PHOTOS', false);
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        self::assertCount(0, $crawler->filter('[data-controller="result-photos"]'));
        self::assertCount(1, $crawler->filter('.file-drop-area input[name="puzzle_add_form[finishedPuzzlesPhoto]"]'));

        $cover = $this->uploadedPhoto($browser);
        $extra = $this->uploadedPhoto($browser);
        $ids = $this->ids($crawler);

        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->newPuzzleSubmission($crawler, 'Kill Switch Photos Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $cover],
            ...$this->row(['form', 'upload:' . $extra]),
            ...$ids,
        ]);
        $this->assertResponseRedirects('/en/time-added/' . $ids['time_id']);

        self::assertNotNull($this->cover($ids['time_id']));
        self::assertSame([], $this->extraPaths($ids['time_id']));
    }

    public function testANewResultIsSavedWithAllItsPhotosAndAResendStoresNothingTwice(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $cover = $this->uploadedPhoto($browser);
        // A phone photo with GPS, serials and the owner's name - stored stripped like the cover
        $second = $this->uploadedPhoto($browser, ExifPhotos::iphoneJpeg(40, 30));
        $third = $this->uploadedPhoto($browser);
        $ids = $this->ids($crawler);

        $request = [
            'puzzle_add_form' => $this->newPuzzleSubmission($crawler, 'Five Photos Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $cover],
            ...$this->row(['form', 'upload:' . $second, 'upload:' . $third]),
            ...$ids,
        ];

        $browser->request('POST', '/en/puzzle-add', $request);
        $this->assertResponseRedirects('/en/time-added/' . $ids['time_id']);

        $coverPath = $this->cover($ids['time_id']);
        self::assertNotNull($coverPath);
        $extras = $this->extraPaths($ids['time_id']);
        self::assertCount(2, $extras);

        $filesystem = self::getContainer()->get(Filesystem::class);
        $playerPrefix = 'players/' . PlayerFixture::PLAYER_REGULAR . '/' . $ids['time_id'] . '-';
        self::assertSame($playerPrefix . $second . '.jpg', $extras[0]);
        self::assertSame($playerPrefix . $third . '.jpg', $extras[1]);

        foreach ($extras as $path) {
            self::assertTrue($filesystem->fileExists($path));
        }

        // Photo privacy: no EXIF/GPS left in the stored photo 2, its privacy-safe summary kept with it
        $stored = new Imagick();
        $stored->readImageBlob($filesystem->read($extras[0]));
        self::assertSame([], $stored->getImageProperties('exif:*'));
        $metadata = $this->connection()->fetchOne('SELECT upload_metadata FROM result_photo WHERE path = :path', ['path' => $extras[0]]);
        self::assertIsString($metadata);
        self::assertStringNotContainsString('GPS', $metadata);
        self::assertStringNotContainsString(ExifPhotos::SERIAL_NUMBER, $metadata);

        // The automatic resend of the same form: answered as the saved result, nothing stored twice
        $browser->request('POST', '/en/puzzle-add', $request);
        $this->assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame($coverPath, $this->cover($ids['time_id']));
        self::assertSame($extras, $this->extraPaths($ids['time_id']));

        // Read side: the owner's own results carry the photos, the data export too
        $solved = array_values(array_filter(
            self::getContainer()->get(GetPlayerSolvedPuzzles::class)->soloByPlayerId(PlayerFixture::PLAYER_REGULAR),
            static fn (object $time): bool => $time->timeId === $ids['time_id'],
        ));
        self::assertSame($extras, $solved[0]->extraPhotos);

        $exported = array_values(array_filter(
            self::getContainer()->get(GetExportableSolvingTimes::class)->byPlayerId(PlayerFixture::PLAYER_REGULAR),
            static fn (object $time): bool => $time->timeId === $ids['time_id'],
        ));
        $urls = explode(' ', $exported[0]->morePhotoUrls);
        self::assertCount(2, $urls);
        self::assertStringEndsWith('/' . $extras[0], $urls[0]);
    }

    public function testAnExpiredPhotoIsLeftOutAndTold(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $cover = $this->uploadedPhoto($browser);
        $ids = $this->ids($crawler);

        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->newPuzzleSubmission($crawler, 'Lost Photo Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $cover],
            // A token the stash does not know, and one photo the browser could not upload
            ...$this->row(['form', 'upload:' . str_repeat('a', 32)], leftOut: 1),
            ...$ids,
        ]);
        $this->assertResponseRedirects('/en/time-added/' . $ids['time_id']);

        self::assertNotNull($this->cover($ids['time_id']));
        self::assertSame([], $this->extraPaths($ids['time_id']));

        $crawler = $browser->followRedirect();
        self::assertStringContainsString('2 photos could not be uploaded', $crawler->text());
    }

    public function testARefusedSubmitKeepsEveryPhotoOfTheRow(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $cover = $this->uploadedPhoto($browser);
        $second = $this->uploadedPhoto($browser);
        $third = $this->uploadedPhoto($browser);
        $submission = $this->newPuzzleSubmission($crawler, 'Refused Photos Puzzle');

        // No time: refused with 422
        $crawler = $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => ['timeHours' => '', 'timeMinutes' => '', 'timeSeconds' => ''] + $submission,
            'photo_stash' => ['finishedPuzzlesPhoto' => $cover],
            ...$this->row(['form', 'upload:' . $third, 'upload:' . $second]),
            ...$this->ids($crawler),
        ]);
        $this->assertResponseStatusCodeSame(422);

        $tiles = $crawler->filter('[data-result-photos-target="tile"]');
        self::assertCount(3, $tiles);
        self::assertSame([$third, $second], [$tiles->eq(1)->attr('data-token'), $tiles->eq(2)->attr('data-token')]);
        // The cover is kept in the form's own field, as before
        self::assertNotSame('', (string) $crawler->filter('input[name="photo_stash[finishedPuzzlesPhoto]"]')->attr('value'));
        // Every kept photo has its preview
        self::assertCount(3, $crawler->filter('[data-result-photos-target="tile"] img'));
    }

    public function testTheEditFormArrangesThePhotos(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $cover = $this->uploadedPhoto($browser);
        $second = $this->uploadedPhoto($browser);
        $third = $this->uploadedPhoto($browser);
        $ids = $this->ids($crawler);

        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->newPuzzleSubmission($crawler, 'Edited Photos Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $cover],
            ...$this->row(['form', 'upload:' . $second, 'upload:' . $third]),
            ...$ids,
        ]);
        $this->assertResponseRedirects();
        $timeId = $ids['time_id'];
        $coverPath = (string) $this->cover($timeId);
        [$secondPath, $thirdPath] = $this->extraPaths($timeId);

        // The edit form shows every photo, the cover first
        $crawler = $browser->request('GET', '/en/edit-time/' . $timeId);
        $this->assertResponseIsSuccessful();
        $tiles = $crawler->filter('[data-result-photos-target="tile"]');
        self::assertSame([$coverPath, $secondPath, $thirdPath], $tiles->each(static fn (Crawler $tile): string => (string) $tile->attr('data-path')));

        // Photo 3 becomes the cover, the old cover goes second, photo 2 is removed, a new photo is added
        $fourth = $this->uploadedPhoto($browser);
        $browser->request('POST', '/en/edit-time/' . $timeId, [
            'edit_puzzle_solving_time_form' => $this->editSubmission($crawler, $ids['new_puzzle_id']),
            ...$this->row(['stored:' . $thirdPath, 'stored:' . $coverPath, 'upload:' . $fourth]),
        ]);
        $this->assertResponseRedirects();

        self::assertSame($thirdPath, $this->cover($timeId));
        $extras = $this->extraPaths($timeId);
        self::assertSame($coverPath, $extras[0]);
        self::assertStringEndsWith($fourth . '.jpg', $extras[1]);
        self::assertCount(2, $extras);
        self::assertFalse(self::getContainer()->get(Filesystem::class)->fileExists($secondPath), 'A removed photo goes from storage');

        // Every photo taken off: no cover, no other photo
        $crawler = $browser->request('GET', '/en/edit-time/' . $timeId);
        $browser->request('POST', '/en/edit-time/' . $timeId, [
            'edit_puzzle_solving_time_form' => $this->editSubmission($crawler, $ids['new_puzzle_id']),
            ...$this->row([]),
        ]);
        $this->assertResponseRedirects();
        self::assertNull($this->cover($timeId));
        self::assertSame([], $this->extraPaths($timeId));
    }

    /**
     * The upload could not work, so the new cover went with the form as a file (`form` ref): the edit handler replaces
     * the cover, the row keeps the old one as photo 2
     */
    public function testAnEditWhoseNewCoverCameAsAFileKeepsTheOldCover(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $cover = $this->uploadedPhoto($browser);
        $ids = $this->ids($crawler);
        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->newPuzzleSubmission($crawler, 'File Cover Photos Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $cover],
            ...$this->row(['form']),
            ...$ids,
        ]);
        $addedCover = (string) $this->cover($ids['time_id']);
        self::assertNotSame('', $addedCover);

        // The frozen test clock would give the edit's new cover the add's name - the old cover gets one of its own
        $oldCover = str_replace('.jpg', '-old.jpg', $addedCover);
        $filesystem = self::getContainer()->get(Filesystem::class);
        $filesystem->write($oldCover, $filesystem->read($addedCover));
        $this->connection()->executeStatement(
            'UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id',
            ['path' => $oldCover, 'id' => $ids['time_id']],
        );

        $crawler = $browser->request('GET', '/en/edit-time/' . $ids['time_id']);
        $file = ExifPhotos::file($this->jpeg());
        $this->files[] = $file;
        $browser->request(
            'POST',
            '/en/edit-time/' . $ids['time_id'],
            ['edit_puzzle_solving_time_form' => $this->editSubmission($crawler, $ids['new_puzzle_id']), ...$this->row(['form', 'stored:' . $oldCover])],
            ['edit_puzzle_solving_time_form' => ['finishedPuzzlesPhoto' => new UploadedFile($file, 'IMG_0002.jpg', 'image/jpeg', null, true)]],
        );
        $this->assertResponseRedirects();

        $newCover = $this->cover($ids['time_id']);
        self::assertNotNull($newCover);
        self::assertNotSame($oldCover, $newCover);
        self::assertSame([$oldCover], $this->extraPaths($ids['time_id']));
        self::assertTrue(self::getContainer()->get(Filesystem::class)->fileExists($oldCover), 'The old cover is still a photo of the result');
    }

    public function testOnlyTheOwnerSeesTheOtherPhotosOnTheProfile(): void
    {
        $browser = $this->browser();
        // TIME_08 is a row of the profile's first page (TIME_01 is not)
        $this->seedPhotosOf(PuzzleSolvingTimeFixture::TIME_08);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $owner = $this->profileResults($browser);
        self::assertStringContainsString('second-photo.jpg', $owner);
        self::assertStringContainsString('result-row-photos', $owner);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $visitor = $this->profileResults($browser);
        self::assertStringContainsString(PuzzleSolvingTimeFixture::TIME_08, $visitor, 'The row itself is listed');
        self::assertStringNotContainsString('second-photo.jpg', $visitor);
        self::assertStringNotContainsString('result-row-photos', $visitor);
    }

    public function testAnEditWithoutTheRowKeepsEveryPhoto(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $cover = $this->uploadedPhoto($browser);
        $second = $this->uploadedPhoto($browser);
        $ids = $this->ids($crawler);
        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->newPuzzleSubmission($crawler, 'No Script Photos Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $cover],
            ...$this->row(['form', 'upload:' . $second]),
            ...$ids,
        ]);
        $extras = $this->extraPaths($ids['time_id']);

        // A browser without the script sends no row: nothing about the photos changes
        $crawler = $browser->request('GET', '/en/edit-time/' . $ids['time_id']);
        $browser->request('POST', '/en/edit-time/' . $ids['time_id'], [
            'edit_puzzle_solving_time_form' => $this->editSubmission($crawler, $ids['new_puzzle_id']),
        ]);
        $this->assertResponseRedirects();
        self::assertSame($extras, $this->extraPaths($ids['time_id']));
    }

    /**
     * Without the script: a new cover picked on the edit form, the submit refused (422), then fixed and sent again - the
     * refused page carries the kept photo in the form's own field, so the new cover is saved (as before the photo row)
     */
    public function testAnEditWithoutTheRowKeepsTheNewCoverOfARefusedSubmit(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $cover = $this->uploadedPhoto($browser);
        $second = $this->uploadedPhoto($browser);
        $ids = $this->ids($crawler);
        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->newPuzzleSubmission($crawler, 'No Script Refused Edit Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $cover],
            ...$this->row(['form', 'upload:' . $second]),
            ...$ids,
        ]);
        $addedCover = (string) $this->cover($ids['time_id']);
        $extras = $this->extraPaths($ids['time_id']);
        self::assertNotSame('', $addedCover);
        self::assertCount(1, $extras);

        // The frozen test clock would give the edit's new cover the add's name - the old cover gets one of its own
        $oldCover = str_replace('.jpg', '-old.jpg', $addedCover);
        $filesystem = self::getContainer()->get(Filesystem::class);
        $filesystem->write($oldCover, $filesystem->read($addedCover));
        $this->connection()->executeStatement(
            'UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id',
            ['path' => $oldCover, 'id' => $ids['time_id']],
        );

        // A new photo with a broken time, no row (no script): refused
        $crawler = $browser->request('GET', '/en/edit-time/' . $ids['time_id']);
        $submission = $this->editSubmission($crawler, $ids['new_puzzle_id']);
        $file = ExifPhotos::file($this->jpeg());
        $this->files[] = $file;
        $crawler = $browser->request(
            'POST',
            '/en/edit-time/' . $ids['time_id'],
            ['edit_puzzle_solving_time_form' => ['timeHours' => '', 'timeMinutes' => '', 'timeSeconds' => ''] + $submission],
            ['edit_puzzle_solving_time_form' => ['finishedPuzzlesPhoto' => new UploadedFile($file, 'IMG_0003.jpg', 'image/jpeg', null, true)]],
        );
        $this->assertResponseStatusCodeSame(422);

        $kept = (string) $crawler->filter('input[name="photo_stash[finishedPuzzlesPhoto]"]')->attr('value');
        self::assertNotSame('', $kept, 'The refused edit form keeps the new photo in the form\'s own field');
        self::assertSame($kept, $crawler->filter('[data-result-photos-target="tile"]')->first()->attr('data-token'));

        // Fixed and sent again - still without the row: the kept photo is the new cover, the other photo stays
        $browser->request('POST', '/en/edit-time/' . $ids['time_id'], [
            'edit_puzzle_solving_time_form' => $this->editSubmission($crawler, $ids['new_puzzle_id']),
            'photo_stash' => ['finishedPuzzlesPhoto' => $kept],
        ]);
        $this->assertResponseRedirects();

        $newCover = $this->cover($ids['time_id']);
        self::assertNotNull($newCover);
        self::assertNotSame($oldCover, $newCover);
        self::assertSame($extras, $this->extraPaths($ids['time_id']));
    }

    /**
     * Slow object storage: once the step's time budget is spent no further new photo is started - the rest is counted
     * as not saved, and the automatic resend stores it without storing the first one twice
     */
    public function testThePhotosStepStopsStartingNewPhotosOnceItsTimeIsSpent(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $second = $this->uploadedPhoto($browser);
        $third = $this->uploadedPhoto($browser);
        $ids = $this->ids($crawler);
        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->newPuzzleSubmission($crawler, 'Slow Storage Photos Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $this->uploadedPhoto($browser)],
            ...$this->row(['form']),
            ...$ids,
        ]);
        $cover = $this->cover($ids['time_id']);
        self::assertNotNull($cover);

        $refs = ['stored:' . $cover, 'upload:' . $second, 'upload:' . $third];
        $bus = self::getContainer()->get(MessageBusInterface::class);

        $outcome = $bus->dispatch(new StoreResultPhotos($ids['time_id'], PlayerFixture::PLAYER_REGULAR, $refs, timeBudgetSeconds: 0))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(ResultPhotosOutcome::class, $outcome);
        self::assertSame(1, $outcome->notSaved, 'The first new photo is stored, the next one is left out');
        $afterFirst = $this->extraPaths($ids['time_id']);
        self::assertCount(1, $afterFirst);
        self::assertStringContainsString($second, $afterFirst[0]);

        // The resend: the stored photo is found, the left-out one stored now
        $outcome = $bus->dispatch(new StoreResultPhotos($ids['time_id'], PlayerFixture::PLAYER_REGULAR, $refs, timeBudgetSeconds: 0))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(ResultPhotosOutcome::class, $outcome);
        self::assertSame(0, $outcome->notSaved);
        $extras = $this->extraPaths($ids['time_id']);
        self::assertCount(2, $extras);
        self::assertSame($afterFirst[0], $extras[0]);
        self::assertStringContainsString($third, $extras[1]);
        self::assertSame($cover, $this->cover($ids['time_id']));
    }

    public function testOnlyWhoMayEditTheResultGetsItsOtherPhotos(): void
    {
        $timeId = PuzzleSolvingTimeFixture::TIME_01;
        $browser = $this->browser();
        $this->seedPhotosOf(PuzzleSolvingTimeFixture::TIME_01);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/result/' . $timeId);
        $this->assertResponseIsSuccessful();
        $owner = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('second-photo.jpg', $owner);
        self::assertStringContainsString('third-photo.jpg', $owner);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/result/' . $timeId);
        $this->assertResponseIsSuccessful();
        $other = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('second-photo.jpg', $other);
        self::assertStringNotContainsString('cover.jpg', $other);
    }

    /**
     * A result of PLAYER_REGULAR with a cover and two more photos
     */
    private function seedPhotosOf(string $timeId): void
    {
        $this->connection()->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/owner/cover.jpg' WHERE id = :id", ['id' => $timeId]);
        $this->connection()->executeStatement(
            'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES'
            . " ('019ae000-0000-7000-8000-000000000001', :id, 'players/owner/second-photo.jpg', 2, NULL, " . TestClock::SQL_NOW . '),'
            . " ('019ae000-0000-7000-8000-000000000002', :id, 'players/owner/third-photo.jpg', 3, NULL, " . TestClock::SQL_NOW . ')',
            ['id' => $timeId],
        );
    }

    private function profileResults(KernelBrowser $browser): string
    {
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR], $browser);
        $component->setRouteLocale('en');

        return $component->render()->toString();
    }

    private function browser(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    /**
     * The inputs result_photos_controller.js writes right before the form is sent
     *
     * @param list<string> $refs
     * @return array<string, mixed>
     */
    private function row(array $refs, int $leftOut = 0): array
    {
        return ['result_photos_present' => '1', 'result_photos' => $refs, 'result_photos_left_out' => (string) $leftOut];
    }

    /**
     * What the browser does when a photo is picked: start the upload, then PUT the photo where the URL points
     */
    private function uploadedPhoto(KernelBrowser $browser, null|string $photo = null): string
    {
        $photo ??= $this->jpeg();
        $browser->request('POST', '/en/photo-upload', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/en/puzzle-add',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: (string) json_encode(['bytes' => strlen($photo), 'type' => 'image/jpeg', 'name' => 'finished.jpg']));
        $this->assertResponseIsSuccessful();

        /** @var array<string, mixed> $answer */
        $answer = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertIsString($answer['token'] ?? null);
        self::assertIsString($answer['url'] ?? null);
        self::assertSame(1, preg_match('~/tmp-uploads/([0-9a-f-]{36})/~', $answer['url'], $match));

        $container = self::getContainer();
        $container->get(Filesystem::class)->write($container->get(PhotoStash::class)->objectKey($match[1], $answer['token']), $photo);

        return $answer['token'];
    }

    /**
     * @return array<string, string>
     */
    private function newPuzzleSubmission(Crawler $crawler, string $name): array
    {
        return [
            '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => $name,
            'puzzlePiecesCount' => '500',
            'timeHours' => '0',
            'timeMinutes' => '41',
            'timeSeconds' => '13',
            'finishedAt' => '12.07.2026',
            'collection' => '__system_collection__',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function editSubmission(Crawler $crawler, string $puzzleId): array
    {
        return [
            '_token' => (string) $crawler->filter('input[name="edit_puzzle_solving_time_form[_token]"]')->attr('value'),
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => $puzzleId,
            'timeHours' => '0',
            'timeMinutes' => '41',
            'timeSeconds' => '13',
            'finishedAt' => '12.07.2026',
        ];
    }

    /**
     * @return array{time_id: string, new_puzzle_id: string}
     */
    private function ids(Crawler $crawler): array
    {
        return [
            'time_id' => (string) $crawler->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => (string) $crawler->filter('input[name="new_puzzle_id"]')->attr('value'),
        ];
    }

    private function cover(string $timeId): null|string
    {
        $cover = $this->connection()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);

        return is_string($cover) ? $cover : null;
    }

    /**
     * @return list<string>
     */
    private function extraPaths(string $timeId): array
    {
        /** @var list<string> $paths */
        $paths = $this->connection()->fetchFirstColumn('SELECT path FROM result_photo WHERE puzzle_solving_time_id = :id ORDER BY position', ['id' => $timeId]);

        return $paths;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(40, 30);
        assert($image !== false);
        imagefilledrectangle($image, 0, 0, 39, 29, (int) imagecolorallocate($image, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }
}
