<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\PhotoUploads;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Services\Storage\UploadSpool;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\TestDouble\ToggleableFailingFilesystemAdapter;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The add-result form while object storage fails (docs/features/photo-uploads/README.md §4.3): never an error page,
 * nothing typed is lost, and a result is never saved without its photo in silence.
 */
final class SaveWithFailingStorageTest extends WebTestCase
{
    private const string UNREACHABLE = 'We could not open your photo just now. It is still in the form';

    public function testAPhotoThatCanNotBeReadBackStaysInTheFormAndTheNextSaveGoesThrough(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/puzzle-add');
        $cover = $this->uploadedPhoto($browser);
        $second = $this->uploadedPhoto($browser);
        $this->storage()->setStuck($cover, $second);

        $submission = $this->submission($crawler, 'Stuck Photo Puzzle');
        $crawler = $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $submission,
            'photo_stash' => ['finishedPuzzlesPhoto' => $cover],
            'result_photos_present' => '1',
            'result_photos' => ['form', 'upload:' . $second],
            ...$this->ids($crawler),
        ]);

        self::assertResponseStatusCodeSame(422);
        $text = $crawler->filter('form')->text();
        self::assertStringContainsString(self::UNREACHABLE, $text);
        self::assertStringNotContainsString('could not be kept', $text);
        self::assertStringNotContainsString('motif or box is required', $text, 'The photo is there');
        self::assertSame(0, $this->database()->fetchOne("SELECT COUNT(*) FROM puzzle WHERE name = 'Stuck Photo Puzzle'"));

        // Everything typed and both photos are still in the form
        self::assertSame('41', $crawler->filter('input[name="puzzle_add_form[timeMinutes]"]')->attr('value'));
        self::assertSame($cover, $crawler->filter('input[name="photo_stash[finishedPuzzlesPhoto]"]')->attr('value'));
        self::assertSame([$cover, $second], $crawler->filter('[data-result-photos-target="tile"]')->each(static fn (Crawler $tile): null|string => $tile->attr('data-token')));

        // The storage answers again: the same form saves
        $this->storage()->setStuck();
        $ids = $this->ids($crawler);
        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $submission,
            'photo_stash' => ['finishedPuzzlesPhoto' => $cover],
            'result_photos_present' => '1',
            'result_photos' => ['form', 'upload:' . $second],
            ...$ids,
        ]);

        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertIsString($this->database()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => $ids['time_id']]));
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM result_photo WHERE puzzle_solving_time_id = :id', ['id' => $ids['time_id']]));
    }

    public function testTheEditFormKeepsAPhotoThatCanNotBeReadBackToo(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/puzzle-add');
        $ids = $this->ids($crawler);
        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->submission($crawler, 'Edited Stuck Photo Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $this->uploadedPhoto($browser)],
            ...$ids,
        ]);
        self::assertResponseRedirects();
        $photo = $this->database()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => $ids['time_id']]);

        $crawler = $browser->request('GET', '/en/edit-time/' . $ids['time_id']);
        $token = $this->uploadedPhoto($browser);
        $this->storage()->setStuck($token);
        $crawler = $browser->request('POST', '/en/edit-time/' . $ids['time_id'], [
            'edit_puzzle_solving_time_form' => [
                '_token' => (string) $crawler->filter('input[name="edit_puzzle_solving_time_form[_token]"]')->attr('value'),
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => $ids['new_puzzle_id'],
                'timeHours' => '0',
                'timeMinutes' => '43',
                'timeSeconds' => '13',
                'finishedAt' => '12.07.2026',
            ],
            'photo_stash' => ['finishedPuzzlesPhoto' => $token],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(self::UNREACHABLE, $crawler->filter('form[name="edit_puzzle_solving_time_form"]')->text());
        self::assertSame('43', $crawler->filter('input[name="edit_puzzle_solving_time_form[timeMinutes]"]')->attr('value'));
        self::assertSame($token, $crawler->filter('input[name="photo_stash[finishedPuzzlesPhoto]"]')->attr('value'));
        self::assertSame($photo, $this->database()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => $ids['time_id']]));
    }

    public function testAPhotoThatNeverArrivedIsStillAskedForAgain(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/puzzle-add');
        $token = $this->uploadedPhoto($browser);
        self::getContainer()->get(Filesystem::class)->delete($this->objectKey($token));

        $crawler = $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->submission($crawler, 'Gone Photo Puzzle'),
            'photo_stash' => ['puzzlePhoto' => $token],
            ...$this->ids($crawler),
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('could not be kept', $crawler->filter('form')->text());
        self::assertCount(0, $crawler->filter('input[name="photo_stash[puzzlePhoto]"]'));
    }

    public function testAPhotoThatCanNotBeWrittenIsSavedAndUploadedLater(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/puzzle-add');
        $token = $this->uploadedPhoto($browser);
        $ids = $this->ids($crawler);
        $this->storage()->setStuck('players/', 'ravensburger');

        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->submission($crawler, 'Spooled Photo Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $token],
            ...$ids,
        ]);

        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        $path = $this->database()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => $ids['time_id']]);
        self::assertIsString($path);
        self::assertTrue(self::getContainer()->get(UploadSpool::class)->hasPayload($path));
        $browser->followRedirect();
        self::assertStringContainsString('it will be uploaded automatically', (string) $browser->getResponse()->getContent());
    }

    /**
     * A refused form keeps a photo it was sent as a file - in the spool, when the storage fails. Nothing is saved, so no
     * page may say that it is
     */
    public function testARefusedFormDuringAnOutageKeepsThePhotoAndDoesNotSayItIsSaved(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/puzzle-add');
        $this->storage()->setFailing(true);

        $crawler = $browser->request(
            'POST',
            '/en/puzzle-add',
            ['puzzle_add_form' => ['timeMinutes' => ''] + $this->submission($crawler, 'Refused Outage Puzzle'), ...$this->ids($crawler)],
            ['puzzle_add_form' => ['finishedPuzzlesPhoto' => new UploadedFile(ExifPhotos::file(ExifPhotos::jpeg(40, 30, null)), 'finished.jpg', 'image/jpeg', null, true)]],
        );

        self::assertResponseStatusCodeSame(422);
        $token = $crawler->filter('input[name="photo_stash[finishedPuzzlesPhoto]"]')->attr('value');
        self::assertNotSame('', (string) $token);
        $browser->request('GET', '/en/puzzle-add');
        self::assertStringNotContainsString('Your data is saved', (string) $browser->getResponse()->getContent());

        // Saved from the spool while the storage is still down
        $ids = $this->ids($crawler);
        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->submission($crawler, 'Refused Outage Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $token],
            ...$ids,
        ]);
        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
    }

    /**
     * "Don't show this result yet": photos 2-5 are copied with the save - one that can not be read was left out silently
     */
    public function testAHiddenResultSaysWhichPhotosItCouldNotKeep(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/puzzle-add');
        $cover = $this->uploadedPhoto($browser);
        $second = $this->uploadedPhoto($browser);
        $this->storage()->setStuck($second);

        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->submission($crawler, 'Hidden Stuck Photo Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $cover],
            'result_photos_present' => '1',
            'result_photos' => ['form', 'upload:' . $second],
            'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-16T10:00', 'timezone' => 'Europe/Prague'],
            ...$this->ids($crawler),
        ]);

        self::assertResponseRedirects('/en/my-profile#hidden-results');
        $browser->followRedirects();
        $browser->request('GET', '/en/my-profile');
        self::assertStringContainsString('Your result is saved, but a photo could not be uploaded', (string) $browser->getResponse()->getContent());
    }

    private function signedIn(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }

    private function storage(): ToggleableFailingFilesystemAdapter
    {
        /** @var object $storage the tests' stand-in, not the service's declared class */
        $storage = self::getContainer()->get('app.storage.s3_adapter');
        self::assertInstanceOf(ToggleableFailingFilesystemAdapter::class, $storage);

        return $storage;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function objectKey(string $token): string
    {
        return self::getContainer()->get(PhotoStash::class)->objectKey(PlayerFixture::PLAYER_REGULAR, $token);
    }

    /**
     * What the browser does when a photo is picked: start the upload, then PUT the photo where the URL points
     */
    private function uploadedPhoto(KernelBrowser $browser): string
    {
        $photo = ExifPhotos::jpeg(40, 30, null);
        $browser->request('POST', '/en/photo-upload', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/en/puzzle-add',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: (string) json_encode(['bytes' => strlen($photo), 'type' => 'image/jpeg', 'name' => 'photo.jpg']));
        self::assertResponseIsSuccessful();

        $answer = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertIsArray($answer);
        $token = $answer['token'] ?? null;
        self::assertIsString($token);
        self::getContainer()->get(Filesystem::class)->write($this->objectKey($token), $photo);

        return $token;
    }

    /**
     * @return array<string, string>
     */
    private function submission(Crawler $crawler, string $puzzleName): array
    {
        return [
            '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => $puzzleName,
            'puzzlePiecesCount' => '500',
            'timeHours' => '0',
            'timeMinutes' => '41',
            'timeSeconds' => '13',
            'finishedAt' => '12.07.2026',
            'collection' => '__system_collection__',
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
}
