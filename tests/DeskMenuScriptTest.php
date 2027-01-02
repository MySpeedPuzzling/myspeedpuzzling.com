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

    /** Each pair: how often the bar was fitted, and how often the browser's observer was told until it was quiet */
    public function testTheBarIsFittedAgainWhenItsLettersOrItsRoomChange(): void
    {
        self::assertSame([
            'first' => [0, 1],
            'same' => [0, 0],
            'letters' => [1, 1],
            'room' => [1, 2],
            'lessThanAPixel' => [0, 1],
            'hidden' => [0, 1],
            'shownAgain' => [0, 1],
            'phone' => [0, 1],
            'word' => true,
            'left' => [0, 0],
        ], self::$facts['theLettersGrowOnAnOpenPage']);
        self::assertSame(
            ['rounds' => array_fill(0, 3, [1, 1, 1, true, 1])],
            self::$facts['aKeptCopyComesBack'],
            'In the copy an old word, on the page one word, one observer that watches it, one answer',
        );
        self::assertSame(['observer' => false, 'word' => false, 'fits' => 1], self::$facts['anOnlineEventsPage'], 'Those pages stay as they are until 28 February 2027');
    }

    /**
     * WebKit often sends `resize` before the media queries have their new answer, and nothing after it: the bar kept the steps of the
     * form before. `fitted`: the widest query that was true each time; the last one counts
     */
    public function testATurnedTabletHasTheBarOfItsNewWidthWhicheverComesFirst(): void
    {
        $facts = static fn (array $fitted, string $menu = 'more', int $closed = 0): array => ['fitted' => $fitted, 'menu' => $menu, 'closed' => $closed, 'afterwards' => 0];

        self::assertSame([
            'onItsSide' => [$facts([576, 992]), $facts([992, 992])],
            'upright' => [$facts([992, 576]), $facts([576, 576])],
            // Upright a phone has no such bar, and its menu goes with it
            'phoneOnItsSide' => [$facts([0, 576], 'none'), $facts([576, 576], 'none')],
            'phoneUpright' => [$facts([576, 0], 'none', 1), $facts([0, 0], 'none', 1)],
            'online' => [$facts([576, 992]), $facts([992, 992])],
        ], self::$facts['aTurnedTablet']);
    }

    public function testNothingStaysOpenBehind(): void
    {
        self::assertSame(['newTab' => 'more', 'after' => 'none'], self::$facts['aLine']);
        self::assertSame(['kept' => 'none', 'visited' => 'none', 'consistent' => true], self::$facts['leavingThePage']);
        self::assertSame(['connected' => 1, 'fits' => 3, 'wider' => 'more', 'narrow' => 'none'], self::$facts['anotherWindow']);
        self::assertSame([], self::$facts['errors']);
    }
}
