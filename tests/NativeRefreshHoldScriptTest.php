<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * No pull to refresh in the Android app under an open card, sheet, window, question or photo (docs/features/mobile-apps/polish.md
 * "A hasty flick on a sheet", "A window's head loaded the page again"): the app has its answer before the finger comes, and may refresh again however the sheet was closed. The script runs
 * in jsdom beside Hotwire's own two listeners (tests/native-refresh-hold-harness.mjs); the race itself is seen on a phone only.
 */
final class NativeRefreshHoldScriptTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    // [held before a finger comes, held after one has lifted, free once it is closed, free after a touch on the page]
    private const array HELD_THEN_FREE = [true, true, true, true];
    private const array NEVER_HELD = [false, false, true, true];

    public function testTheAnswerStandsAsLongAsACardOrASheetIsOpen(): void
    {
        [$card, $window, $sheets, $shared] = $this->scenarios(['card', 'window', 'sheets', 'shared']);

        self::assertSame([
            'handle' => self::HELD_THEN_FREE,
            'beside' => self::HELD_THEN_FREE,
            'back' => self::HELD_THEN_FREE,
            'flick' => self::HELD_THEN_FREE,
            'the same person' => self::HELD_THEN_FREE,
            'next' => true,
            'dark' => true,
            // [closed, held]
            'short' => [false, true],
            'marks' => false,
        ], $card);
        self::assertSame(['handle' => self::HELD_THEN_FREE, 'back' => self::HELD_THEN_FREE, 'flick' => self::HELD_THEN_FREE, 'marks' => false], $window);
        self::assertSame(self::HELD_THEN_FREE, $sheets['filters']);
        self::assertSame(self::HELD_THEN_FREE, $sheets['list'], 'The list behind ⋯');
        self::assertTrue($sheets['dark'], 'A finger on the dark beside the filters');
        self::assertSame([true, true, true, true], $shared, 'The window from the server, whatever its content is');
    }

    public function testEveryWindowHoldsItAndGivesItBackWhicheverWayItGoes(): void
    {
        [$windows, $questions, $stacked] = $this->scenarios(['windows', 'questions', 'stacked']);
        // What the pages mark themselves
        $own = ['filters', 'lines'];

        self::assertSame([
            'x' => self::HELD_THEN_FREE,
            'cancel' => self::HELD_THEN_FREE,
            'back' => self::HELD_THEN_FREE,
            'beside' => self::HELD_THEN_FREE,
            'saved' => self::HELD_THEN_FREE,
            'wide' => self::HELD_THEN_FREE,
            'places' => [true, true],
            // Taken out of the page without a word: [a touch on the page, after it]
            'taken' => [false, false],
        ], $windows);
        self::assertSame([
            // [held, held under a finger, held after it, free once it is closed, free after a touch on the page]
            'dialog' => [true, true, true, true, true],
            'viewer' => [true, true, true, true, true],
            'left' => [false, false, false, true, true],
            'marks' => $own,
        ], $questions);
        // [window, window over it, question over both, question gone, window over it gone, the last one asks and stays, gone]
        self::assertSame([[true, true, true, true, true, true, false], false, ['modal-content', ...$own]], $stacked, 'A sheet\'s own content is marked for good (native_sheets.js)');
    }

    public function testThePageThatGoesGivesPullToRefreshBack(): void
    {
        self::assertSame([[
            // [held, its mark in a copy, held after it, its mark in a copy, held again after a finger on the card that stayed]
            'turbo:before-cache' => [true, true, false, false, true],
            'turbo:before-render' => [true, true, false, false, true],
            'pagehide' => [true, true, false, false, true],
            'visit' => [false, false, false],
            'silent' => [false, false],
        ]], $this->scenarios(['leaves']));
    }

    public function testTwoSheetsALostFingerAndAnEarlyOne(): void
    {
        self::assertSame([[
            // [window open, card closed, held for the card, the window's mark, held once both are closed]
            'two' => [false, false, true, false, false],
            // [closed, held, held after Back]
            'cancel' => [false, true, false],
            // [the finger's own answer while the window goes, after it, a touch on the page]
            'early' => [true, false, false],
        ]], $this->scenarios(['edges']));
    }

    public function testEverythingElseIsAsBefore(): void
    {
        [$others, $onlineEvent, $otherApps] = $this->scenarios(['others', 'onlineEvent', 'otherApps']);

        self::assertSame(['menu' => self::NEVER_HELD], $others);
        self::assertSame(['card' => false, 'marks' => [], 'window' => false, 'heard' => []], $onlineEvent, 'The pages of online events stay as they are until 28 February 2027');
        // [closed, the attribute answers the touch as ever, closed by a flick, held on the page]
        self::assertSame(['none' => [false, true, true, false], 'fails' => [false, true, true, false]], $otherApps);
    }

    public function testOnlyTheAndroidAppHasItAndItsLibraryKnowsTheMessage(): void
    {
        self::assertMatchesRegularExpression(
            "/if \(window\.nativePlatform === 'android'\) \{[^}]*installNativeRefreshHold\(window\);[^}]*\}/",
            $this->read('assets/app.js'),
        );
        self::assertStringContainsString(
            '"dev.hotwire:core:1.4.1"',
            $this->read('android/app/build.gradle.kts'),
            'The names in assets/native_refresh_hold.js are of this version (core/assets/js/turbo.js: TurboSessionChannel, elementTouchStarted, elementTouchEnded). Look them up in the new one',
        );
    }

    private function read(string $file): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $file);
    }

    /**
     * @param list<string> $scenarios
     *
     * @return list<array<array-key, mixed>>
     */
    private function scenarios(array $scenarios): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-refresh-hold-harness.mjs']);
        $process->setInput(json_encode($scenarios, JSON_THROW_ON_ERROR));
        $process->setTimeout(90);
        $process->mustRun();

        /** @var list<array<array-key, mixed>> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($scenarios), $facts);

        return $facts;
    }
}
