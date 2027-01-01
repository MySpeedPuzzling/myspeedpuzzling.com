<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * What the live video's SDK tells Cloudflare (docs/features/online-competitions/venue.md §2.7): the real
 * @cloudflare/realtimekit of node_modules, built the way webpack builds it (assets/build/realtimekit-navigator-loader.js),
 * runs in a made-up browser whose devices are all called "Anna's AirPods" - it starts, joins, publishes our camera and
 * microphone, loses its connection, meets a new device, leaves, and meets one more (tests/online-realtimekit-sdk-harness.mjs).
 * No name and no id of a device, and nothing of the page leaves through fetch, XHR, a beacon or a socket - while the same
 * SDK without our build step gives the names away, which proves that the harness would see them.
 *
 * **A new version of the SDK fails here on purpose:** read again what it sends before the number is changed.
 */
final class OnlineRealtimeKitSdkScriptTest extends TestCase
{
    private const string CHECKED_VERSION = '2.2.0';

    public function testTheRealSdkLearnsNoNameOfADeviceAndSendsNothingOfThePage(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        if (is_dir(__DIR__ . '/../node_modules/@cloudflare/realtimekit') === false && getenv('CI') === false) {
            self::markTestSkipped('node_modules of this checkout are older than the SDK - npm install; CI always runs it.');
        }

        $process = new Process([$node, __DIR__ . '/online-realtimekit-sdk-harness.mjs'], timeout: 90);
        $process->mustRun();

        /** @var array{version: string, asItIs: array{found: array<string, int>}, built: array{steps: array<string, bool|string>, seen: list<string>, afterLeaving: int, channels: list<string>, statisticsNameCamera: bool, found: array<string, int>}, anotherWayStopsTheBuild: list<bool>, ourCalls: array<string, int>, anotherSdkStopsTheBuild: list<bool|string>, layersHandedOn: array<int|string, list<mixed>>, drawnByTheSdk: list<string>, page: array{labels: list<string>, ownProperties: list<string>}} $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(self::CHECKED_VERSION, $result['version']);
        self::assertGreaterThan(0, $result['asItIs']['found']["the device's name"], 'as it comes it tells - else this test sees nothing');
        self::assertGreaterThan(0, $result['asItIs']['found']["the device's id"]);

        $built = $result['built'];
        self::assertSame([
            "the device's name" => 0,
            "the device's id" => 0,
            'the address of the page' => 0,
            'the personal link' => 0,
            "the event's slug" => 0,
            'an id of ours' => 0,
            'the title of the page' => 0,
            'the page before' => 0,
            'our own storage' => 0,
        ], $built['found']);
        self::assertSame(['videoinput|camera||', 'audioinput|microphone||', 'audiooutput|speaker||'], $built['seen']);

        // ... and it works as before: our tracks on, the connection found again, its statistics sent - also after leaving
        self::assertSame([
            'joined' => 'done',
            'camera' => true,
            'microphone' => true,
            'connected' => true,
            'asked to join' => 'done',
            'connection lost and found' => true,
            'camera again' => true,
            'microphone off' => false,
            'left' => 'done',
        ], $built['steps']);
        self::assertSame(['fetch', 'socket'], $built['channels']);
        self::assertTrue($built['statisticsNameCamera']);
        self::assertGreaterThan(0, $built['afterLeaving']);

        self::assertSame([true, true, true, true], $result['anotherWayStopsTheBuild']);

        // The layers of a camera and its bitrate (assets/online/realtimekit_layers.js, venue.md §2.1 "Layers"): our calls stand
        // where the SDK decides them, no other way to ask for a layer is left, and an SDK changed there stops the build
        self::assertSame(['simulcastOf' => 1, 'simulcastLayer' => 1, 'keepRoom' => 1, 'addSender' => 3, 'saysModified' => 1, 'otherLayersLeft' => 0], $result['ourCalls']);
        self::assertSame(array_fill(0, 10, true), $result['anotherSdkStopsTheBuild']);

        // The large size kept (realtimekit_layers.js `keep`): every function of the SDK on the way hands our word on, and
        // the request that goes out never lets the server step down; the other two ask as before
        $large = ['preferredRid' => 'h', 'priorityOrdering' => 'asciibetical', 'ridNotAvailable' => 'asciibetical'];
        self::assertSame([
            0 => [[['preferredRid' => 'q', 'priorityOrdering' => 'none', 'ridNotAvailable' => 'asciibetical']], 0, 0],
            1 => [[$large], 1, 1],
            'keep' => [[[...$large, 'priorityOrdering' => 'none']], 'keep', 'keep'],
        ], $result['layersHandedOn']);
        self::assertSame([], $result['drawnByTheSdk'], 'the SDK changes the layer of a picture it draws itself');

        // The page's own devices keep their names - the pickers need them - and nothing was put on the browser's objects
        self::assertSame(["Anna's AirPods"], $result['page']['labels']);
        self::assertSame(['extra'], $result['page']['ownProperties']);
    }
}
