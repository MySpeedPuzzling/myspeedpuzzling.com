<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The Android app keeps one WebView per tab and every one stays `visible` to its page, so a scanner left open in a tab
 * the player switched away from kept the camera running (docs/features/barcode-scanner/README.md §5.12). The tab shown
 * tells the other tabs' pages (assets/native_tab_front.js) and their scanner gives the camera back until its tab is shown
 * again. Runs three tabs in jsdom (tests/native-tab-front-harness.mjs).
 */
final class NativeTabFrontScriptTest extends TestCase
{
    public function testAScannerInATabLeftGivesTheCameraBackUntilItsTabIsShownAgain(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-tab-front-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, mixed> $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertTrue($result['installedOnce'], 'installed twice on one page: two listeners, two messages');
        self::assertSame(['home' => true, 'add' => false, 'me' => true], $result['atStart'], 'Add shown: the other tabs are behind');

        self::assertSame([
            'behind' => ['home' => false, 'add' => true, 'me' => true],
            'left' => ['home' => 1, 'add' => 1, 'me' => 1],
            'camera' => ['start', 'stop'],
        ], $result['homeShown'], 'the tab left must give the camera back');

        $appBackOnHome = $result['appBackOnHome'];
        self::assertIsArray($appBackOnHome);
        self::assertSame(['start', 'stop'], $appBackOnHome['camera'], 'the app back with Home in front started the hidden tab\'s camera');
        self::assertSame(['home' => 1, 'add' => 1, 'me' => 1], $appBackOnHome['left'], 'a page already behind is told once');

        self::assertSame([
            'behind' => ['home' => true, 'add' => false, 'me' => true],
            'camera' => ['start', 'stop', 'start'],
        ], $result['addShownAgain'], 'the scanner must take the camera again when its tab is shown');

        self::assertSame(['camera' => ['stop'], 'resumes' => true], $result['openingLeft'], 'a camera still opening must be closed too');
        self::assertSame(['whileHidden' => ['stop'], 'afterVisible' => ['stop', 'start']], $result['shownWhileHidden'], 'the camera waits until the WebView is visible');
        self::assertSame(['before' => true, 'after' => false], $result['tapClears'], 'a tap on the page proves it is in front');
        self::assertSame(['camera' => [], 'resumes' => false], $result['idleLeft'], 'a scanner not scanning must stay off');
        self::assertSame(['camera' => [], 'resumes' => false], $result['neverOpened'], 'a scanner never opened must not start after a tab round trip');
        self::assertSame(['boxes' => [], 'hidden' => ['denied']], $result['noCamera'], 'no camera here: our own panel with "Type the code instead"');
        self::assertFalse($result['webWithoutChannel']);
    }
}
