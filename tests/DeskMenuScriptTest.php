<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The menus of the computer's top bar (assets/controllers/desk_menu_controller.js, real Stimulus in jsdom on a virtual
 * clock: tests/desk-menu-harness.mjs). A mouse opens by resting and closes a moment after it left, a click holds, a
 * finger only taps, the keyboard gets in, through and out, and only one thing is open at a time.
 */
final class DeskMenuScriptTest extends TestCase
{
    /** @var array<string, mixed> */
    private static array $facts = [];

    public static function setUpBeforeClass(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/desk-menu-harness.mjs']);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::$facts = $facts;
    }

    public function testAMouseOpensByRestingAndHasTimeToReachTheMenu(): void
    {
        self::assertSame(['before' => 'none', 'after' => 'more'], self::$facts['aMouseRests']);
        self::assertSame(['still' => 'none', 'moved' => 'more'], self::$facts['aPageUnderAMouseAtRest'], 'Back from the keyboard with the mouse on a word opens nothing');
        self::assertSame(
            ['still' => 'none', 'sameSpot' => 'none', 'moved' => 'me', 'away' => 'none', 'back' => 'me'],
            self::$facts['somethingOverTheBarCloses'],
            'After the X of a big picture, which lies over Me, the menu waits for the next real move',
        );
        self::assertSame(['stays' => 'more'], self::$facts['aMenuComesUnderAMouseAtRest']);
        self::assertSame(['after' => 'none'], self::$facts['aMouseCrosses'], 'Only crossing the bar opens nothing');
        self::assertSame(['between' => 'more', 'inMenu' => 'more', 'justLeft' => 'more', 'after' => 'none'], self::$facts['theWayFromTheWordToItsMenu']);
    }

    public function testAClickKeepsItOpenUntilTheNextOne(): void
    {
        self::assertSame([
            'held' => 'more',
            'other' => 'more',
            'closed' => 'none',
            'quiet' => 'none',
            'again' => 'more',
        ], self::$facts['aClickHolds'], 'Closed by a click, it opens by hover only after the mouse has left the word');
        self::assertSame(['after' => 'me', 'consistent' => true], self::$facts['anotherWord'], 'One menu at a time');
        self::assertSame(['inside' => 'more', 'after' => 'none'], self::$facts['outside']);
    }

    public function testAFingerOnlyTaps(): void
    {
        self::assertSame(['resting' => 'none', 'tapped' => 'more', 'again' => 'none'], self::$facts['aFinger']);
    }

    public function testTheKeyboardGetsInThroughAndOut(): void
    {
        self::assertSame([
            'up' => 'none',
            'first' => ['me', 'me-1'],
            'last' => 'me-2',
            'backOnWord' => 'word-me',
            'escaped' => ['none', 'word-me'],
            'tabbedOut' => ['none', 'field'],
        ], self::$facts['theKeyboard']);
        self::assertSame(['first' => 'more-2', 'back' => 'word-more'], self::$facts['aWordThatIsInTheBarIsNoLineOfMore']);
        self::assertSame(['after' => ['none', 'field']], self::$facts['escapeAfterHover'], 'The field somebody types in keeps the keyboard');
    }

    public function testTheBellsListAndAMenuAreNeverOpenTogether(): void
    {
        self::assertSame(['opensTheBell' => 'none', 'hovered' => 'none', 'clicked' => 'more', 'bell' => false], self::$facts['theBell']);
    }

    public function testNothingStaysOpenBehind(): void
    {
        self::assertSame(['newTab' => 'more', 'after' => 'none'], self::$facts['aLine']);
        self::assertSame(['kept' => 'none', 'visited' => 'none', 'consistent' => true], self::$facts['leavingThePage']);
        self::assertSame(['connected' => 1, 'fits' => 3, 'wider' => 'more', 'narrow' => 'none'], self::$facts['anotherWindow']);
        self::assertSame([], self::$facts['errors']);
    }
}
