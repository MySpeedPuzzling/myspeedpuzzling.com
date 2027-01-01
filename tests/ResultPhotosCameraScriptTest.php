<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/result-photos.md "Camera on Android" - the add form as the server renders it for each platform, run
 * with the real photo row controller (assets/controllers/result_photos_controller.js) in jsdom
 * (tests/result-photos-camera-harness.mjs): "Take photo" shows only where the picker has no camera, and its photo
 * joins the row like a picked one. The markup per platform alone: ResultPhotosFormTest.
 */
final class ResultPhotosCameraScriptTest extends WebTestCase
{
    private const string ANDROID_CHROME = 'Mozilla/5.0 (Linux; Android 15; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36';
    private const string IPHONE_SAFARI = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.1 Mobile/15E148 Safari/604.1';
    private const string DESKTOP_CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';
    private const string ANDROID_APP = 'Mozilla/5.0 (Linux; Android 16; wv) AppleWebKit/537.36 Chrome/143.0.0.0 Mobile Safari/537.36 MySpeedPuzzling Android/1.4.0; build/1400; Hotwire Native Android; Turbo Native Android; bridge-components: [button photo-camera]';
    private const string OLD_ANDROID_APP = 'Mozilla/5.0 (Linux; Android 16; wv) AppleWebKit/537.36 Chrome/143.0.0.0 Mobile Safari/537.36 MySpeedPuzzling Android/1.3.1; build/1300; Hotwire Native Android; Turbo Native Android; bridge-components: [button]';
    private const string IOS_APP = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 MySpeedPuzzling iOS/1.4.0; build/1400; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button photo-camera]';

    public function testTakePhotoShowsWhereThePickerHasNoCamera(): void
    {
        [$androidChrome, $iphone, $desktop, $app, $oldApp, $iosApp] = $this->rendered([
            ['userAgent' => self::ANDROID_CHROME, 'flow' => null],
            ['userAgent' => self::IPHONE_SAFARI, 'flow' => null],
            ['userAgent' => self::DESKTOP_CHROME, 'flow' => null],
            ['userAgent' => self::ANDROID_APP, 'flow' => null],
            ['userAgent' => self::OLD_ANDROID_APP, 'flow' => null],
            ['userAgent' => self::IOS_APP, 'flow' => null],
        ]);

        // Chrome on Android: its photo picker for image/* has no camera - and the app whose shell's camera works
        $withCamera = ['cameraTile' => true, 'addTile' => true, 'galleryHidden' => true, 'order' => ['camera', 'add']];
        self::assertSame($withCamera, $androidChrome);
        self::assertSame($withCamera, $app);
        // iOS has Take Photo in its own menu, a computer has no camera to speak of, an older Android binary's would fail
        $withoutCamera = ['cameraTile' => false, 'addTile' => true, 'galleryHidden' => true, 'order' => ['add']];
        self::assertSame($withoutCamera, $iphone);
        self::assertSame($withoutCamera, $desktop);
        self::assertSame($withoutCamera, $oldApp);
        self::assertSame($withoutCamera, $iosApp);
    }

    public function testAPhotoTakenJoinsTheRowLikeAPickedOne(): void
    {
        $userAgents = [self::ANDROID_CHROME, self::ANDROID_APP];
        $results = $this->rendered(array_map(static fn (string $userAgent): array => ['userAgent' => $userAgent, 'flow' => 'add'], $userAgents));

        foreach ($userAgents as $index => $userAgent) {
            $facts = $results[$index];

            self::assertSame(['camera' => 1, 'gallery' => 0], $facts['opened'], $userAgent);
            // One tile, its background upload, the form hears nothing (no second upload by submit_prevention), the
            // camera's input emptied again
            // ... and the photo comes first, the cover - "Take photo" and "Add photo" stay last
            self::assertSame(['tiles' => 1, 'uploads' => ['camera.jpg'], 'formChanges' => 0, 'cameraValue' => '', 'cameraTile' => true, 'order' => ['cover', 'camera', 'add']], $facts['afterPhoto'], $userAgent);
            self::assertSame(['tiles' => 5, 'cameraTile' => false, 'addTile' => false, 'order' => ['cover', 'photo', 'photo', 'photo', 'photo']], $facts['atFive'], $userAgent);
            // The camera's photo is the cover, sent as its token like any picked photo; the camera's input has no name
            self::assertSame(['refs' => ['form', 'upload:tok-1', 'upload:tok-2', 'upload:tok-3', 'upload:tok-4'], 'cover' => 'tok-0', 'cameraName' => null], $facts['committed'], $userAgent);
            self::assertSame(['tiles' => 4, 'cameraTile' => true, 'addTile' => true, 'order' => ['cover', 'photo', 'photo', 'photo', 'camera', 'add']], $facts['afterRemove'], $userAgent);
        }
    }

    /**
     * The phone's file may change before it is sent (assets/photo_readability.js): every photo of the row is read at once and
     * its copy goes up; one that cannot be read, or has no bytes, leaves the row with a word
     */
    public function testThePhotosOfTheRowAreSentFromMemory(): void
    {
        [$facts] = $this->rendered([['userAgent' => self::ANDROID_CHROME, 'flow' => 'read']]);
        $copy = static fn (string $name): array => ['another' => true, 'name' => $name, 'type' => 'image/jpeg', 'date' => true, 'size' => 10];

        self::assertSame([
            // Said on the row; the next page says it only for one that went while Save waited
            'leftOut' => ['0', '1'],
            'tiles' => 2,
            'sent' => [$copy('a.jpg'), $copy('b.jpg')],
            'said' => true,
            'reports' => [
                ['event' => 'photo_dropped', 'reason' => 'unreadable', 'detectedOn' => 'pick', 'bytes' => 10, 'error' => 'NotReadableError: The requested file [file] could not be read'],
                ['event' => 'photo_dropped', 'reason' => 'empty', 'detectedOn' => 'pick', 'bytes' => 0, 'error' => null],
            ],
        ], $facts);
    }

    /**
     * One way to add at a time with a mouse: the wide place to drop while there is no photo, "Add photo" from the first on -
     * dropping works on the whole row either way.
     */
    public function testAComputerShowsTheWidePlaceToDropOnlyWithoutAPhoto(): void
    {
        [$facts] = $this->rendered([['userAgent' => self::DESKTOP_CHROME, 'flow' => 'computer']]);

        self::assertSame(['wide' => true, 'order' => []], $facts['empty']);
        self::assertSame(['wide' => false, 'order' => ['cover', 'add'], 'focus' => 'addTile'], $facts['one']);
        self::assertSame(['wide' => false, 'order' => ['cover', 'photo', 'photo', 'photo', 'photo']], $facts['five']);
        self::assertSame(['wide' => false, 'order' => ['cover', 'photo', 'photo', 'photo', 'add']], $facts['four']);
        self::assertSame(['wide' => true, 'order' => []], $facts['none']);
    }

    /**
     * The edit form (and a refused submit) renders its photos before the tiles: a photo taken goes after them, never
     * after "Take photo", and made the cover it moves in front
     */
    public function testAPhotoTakenOnTheEditFormGoesAfterTheStoredOnes(): void
    {
        [$facts, $computer] = $this->rendered([
            ['userAgent' => self::ANDROID_CHROME, 'flow' => 'edit'],
            ['userAgent' => self::DESKTOP_CHROME, 'flow' => 'computer'],
        ], '/en/edit-time/' . PuzzleSolvingTimeFixture::TIME_01, static function (): void {
            self::getContainer()->get(Connection::class)->executeStatement(
                'UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id',
                ['path' => 'players/camera-walk/cover.jpg', 'id' => PuzzleSolvingTimeFixture::TIME_01],
            );
        });

        // With a mouse the photo that is there leaves only the tile
        self::assertSame(['wide' => false, 'order' => ['cover:stored', 'add']], $computer['empty']);

        self::assertSame(['cover:stored', 'camera', 'add'], $facts['order']);
        self::assertIsArray($facts['afterPhoto']);
        self::assertSame(['cover:stored', 'photo', 'camera', 'add'], $facts['afterPhoto']['order']);
        self::assertSame(['cover', 'photo:stored', 'camera', 'add'], $facts['afterCover']);
        self::assertSame(['upload:tok-0', 'stored:players/camera-walk/cover.jpg'], $facts['committed']);
    }

    /**
     * "The box" beside the row (docs/features/result-photos.md "The photo of the box"): with the puzzle, without a jump of
     * its photo, and never with a hidden result.
     */
    public function testTheBoxStandsBesideTheRowOnlyWhereItIsAskedFor(): void
    {
        [$computer, $android] = $this->rendered([
            ['userAgent' => self::DESKTOP_CHROME, 'flow' => 'box'],
            ['userAgent' => self::ANDROID_CHROME, 'flow' => 'box'],
        ], '/en/puzzle-add/' . PuzzleFixture::PUZZLE_1000_03, static function (): void {
            self::getContainer()->get(Connection::class)->executeStatement(
                "UPDATE puzzle SET image = 'main.jpg', hide_until = NULL, hide_image_until = NULL WHERE id = :id",
                ['id' => PuzzleFixture::PUZZLE_1000_03],
            );
        });
        $notNeeded = 'This puzzle needs no photo of its box, so yours is not sent.';

        // Empty, a field is a tile with its name in it; where "Take photo" has a tile of its own the name stands above
        self::assertSame(['beside' => true, 'finished' => ['emptyTile'], 'box' => ['emptyTile'], 'said' => ''], $computer['opened']);
        self::assertSame(['beside' => true, 'finished' => ['partName', 'cameraTile', 'addTile'], 'box' => ['partName', 'cameraTile', 'addTile'], 'said' => ''], $android['opened']);

        foreach ([$computer, $android] as $facts) {
            self::assertSame([], $facts['nothing']);
            self::assertIsArray($facts['picked']);
            self::assertSame(['partName'], $facts['picked']['box']);
            self::assertSame(['boxPhoto'], $facts['picked']['uploads']);
            self::assertSame(0, $facts['picked']['formChanges']);
            self::assertSame(1, $facts['picked']['waitedFor']);
            self::assertSame('One photo of the box is enough, the others were left out.', $facts['picked']['error']);
            // Its upload could not work: the form goes, and the next page says so
            self::assertSame(['id', 'box_photo[left_out]=1'], $facts['picked']['sentWithoutUpload']);
            self::assertSame(['The photo of the box was not uploaded. Your result is saved without it, or pick the photo again.', '', ''], $facts['failed']);
            self::assertSame([false, true, false], $facts['failedSign'], 'the sign of a mistake stands only beside words');
            // Whatever its upload says stands in the place of the help, where a chosen photo has room for each of it: Save
            // below never moves meanwhile
            self::assertSame([
                'opened' => [],
                'withTheHelp' => [true, true],
                'words' => [
                    'Uploading the photo of the box… N%',
                    'The connection dropped - trying again in a moment…',
                    'Slow connection - uploading the photo… N%. You can keep filling in the form.',
                    'The photo of the box was not uploaded. Your result is saved without it, or pick the photo again.',
                ],
                'missing' => [],
                'uploaded' => 6,
                'removed' => [],
            ], $facts['room']);
            self::assertSame(['id', 'box_photo[token]=tok-box'], $facts['sent']);
            self::assertSame(0, $facts['finishedPhotos']);

            self::assertIsArray($facts['hasOne']);
            self::assertSame([false, $notNeeded, [], 0], [$facts['hasOne']['beside'], $facts['hasOne']['said'], $facts['hasOne']['sent'], $facts['hasOne']['waitedFor']]);
            self::assertIsArray($facts['another']);
            self::assertSame([true, '', $facts['sent']], [$facts['another']['beside'], $facts['another']['said'], $facts['another']['sent']]);
            self::assertSame(['beside' => false, 'sent' => []], $facts['noAnswer']);
            self::assertSame(['beside' => false, 'sent' => []], $facts['typed']);
            self::assertSame(['beside' => true, 'sent' => $facts['sent']], $facts['back']);
            // The puzzle the page opened with and one answered before are not asked about again
            self::assertSame(3, $facts['asked']);

            self::assertIsArray($facts['hiddenResult']);
            self::assertSame([false, 'While this result is hidden, the photo of the box is not sent. You can add it later by editing the result.', []], [$facts['hiddenResult']['beside'], $facts['hiddenResult']['said'], $facts['hiddenResult']['sent']]);
            self::assertSame(['beside' => true, 'sent' => $facts['sent']], $facts['shownAgain']);
            self::assertIsArray($facts['removed']);
            self::assertSame([true, []], [$facts['removed']['beside'], $facts['removed']['sent']]);
            self::assertSame(['id', 'box_photo[left_out]=1'], $facts['lostWhileSaving']);
        }

        // Alone, the row is what it was
        self::assertIsArray($computer['hasOne']);
        self::assertSame(['dropzone'], $computer['hasOne']['finished']);
        self::assertIsArray($android['hasOne']);
        self::assertSame(['cameraTile', 'addTile'], $android['hasOne']['finished']);
    }

    /**
     * @param list<array{userAgent: string, flow: 'add'|'box'|'edit'|'computer'|'read'|null}> $entries
     * @param (callable(): void)|null $before
     * @return list<array<string, mixed>>
     */
    private function rendered(array $entries, string $page = '/en/puzzle-add', null|callable $before = null): array
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        if ($before !== null) {
            $before();
        }

        $input = [];

        foreach ($entries as $entry) {
            $crawler = $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => $entry['userAgent']]);
            self::assertResponseIsSuccessful();
            $input[] = [...$entry, 'html' => $crawler->filter('[data-controller="result-photos"]')->closest('form')?->outerHtml()];
        }

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, '--no-warnings', __DIR__ . '/result-photos-camera-harness.mjs']);
        $process->setInput((string) json_encode($input, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($results);

        foreach ($results as $result) {
            self::assertIsArray($result);
            self::assertArrayNotHasKey('crashed', $result, json_encode($result['crashed'] ?? null, JSON_THROW_ON_ERROR));
        }

        /** @var list<array<string, mixed>> $results */
        return $results;
    }
}
