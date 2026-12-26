<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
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
     * @param list<array{userAgent: string, flow: 'add'|'edit'|'computer'|null}> $entries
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
