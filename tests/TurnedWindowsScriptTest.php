<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A tablet or a phone is turned while a small window is open (tests/turned-windows-harness.mjs, the real controllers in jsdom).
 * WebKit often sends `resize` before the media query has its new answer, and nothing after it: every pair below is that order and
 * the other one, and both end in the same state.
 */
final class TurnedWindowsScriptTest extends TestCase
{
    /** @var array<string, mixed> */
    private static array $facts = [];

    public static function setUpBeforeClass(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/turned-windows-harness.mjs']);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::$facts = $facts;
    }

    public function testTheCardIsASheetUprightAndStandsBesideThePersonOnItsSide(): void
    {
        self::assertSame($this->turns(beside: ['338px', '84px'], onATablet: [['592px', '84px'], ['192px', '284px']]), self::$facts['card']);
        self::assertSame([], self::$facts['errors']);
    }

    public function testSoDoesTheMenuOfAnEvent(): void
    {
        self::assertSame($this->turns(beside: ['30px', '124px'], onATablet: [['630px', '124px'], ['230px', '324px']]), self::$facts['menu']);
    }

    /**
     * It was placed once, when it opened: a tablet turned upright had it beside its screen
     */
    public function testTheLineUpWindowStaysUnderWhatOpenedIt(): void
    {
        $turn = static fn (string|array $before, string|array $after): array => ['before' => $before, 'after' => $after, 'told' => 0, 'listening' => [2, 0]];
        $popover = ['300px', '126px', '', '262px'];

        self::assertSame([
            'upright' => array_fill(0, 2, $turn($popover, 'sheet')),
            'onItsSide' => array_fill(0, 2, $turn('sheet', $popover)),
            // 380 px wide, on a screen of 1200 and then of 800 px
            'tablet' => [$turn(['812px', '126px', '', '662px'], ['412px', '326px', '', '862px'])],
        ], self::$facts['lineUp']);
    }

    /**
     * WebKit moves the page after `resize` as well, in several steps, and an iPad's innerWidth is still the old one: the card hung
     * over the lower edge until somebody touched the page. 300 by 200 px on a screen of 1200 by 800
     */
    public function testBothStandAnewAtEveryStepThePageStillMovesAfterTheTurn(): void
    {
        self::assertSame([
            'card' => [
                'turned' => ['592px', '12px'],
                // The person above the screen, near its lower edge and where the page comes to rest
                'moved' => [['592px', '12px'], ['592px', '588px'], ['592px', '184px']],
                // The page grew by 110 px above the person after its last scroll
                'grown' => ['592px', '294px'],
                // The finger came before the frame of the last move: 16 px above the person, as at the next scroll
                'touched' => ['592px', '274px'],
                'scrolled' => [['592px', '224px'], ['592px', '-916px'], ['592px', '184px']],
                // After the finger, in the next turn and closed
                'watched' => [0, 1, 0],
            ],
            'lineUp' => [
                'turned' => ['812px', '8px', '', '780px'],
                'moved' => [['812px', '8px', '', '780px'], ['812px', '', '106px', '682px'], ['812px', '226px', '', '562px']],
                'grown' => ['812px', '336px', '', '452px'],
                'touched' => ['812px', '316px', '', '472px'],
                // Nobody scrolls the page under a window: what moves it now is a keyboard
                'scrolled' => array_fill(0, 3, ['812px', '316px', '', '472px']),
                'watched' => [0, 1, 0],
            ],
        ], self::$facts['settles']);
    }

    public function testWithoutATurnTheCardLeavesTheWindowWithItsPerson(): void
    {
        self::assertSame(
            [['592px', '84px'], ['592px', '44px'], ['592px', '-916px'], ['592px', '1484px'], ['592px', '84px']],
            self::$facts['scrolls'],
        );
    }

    /**
     * "Estimates for" is a line of the menu of "Display", closed by then: the window was left where it stood before the turn,
     * beside an upright tablet's screen
     */
    public function testAWindowOpenedFromAMenuStandsAtTheMenusButton(): void
    {
        $upright = ['412px', '326px', '', '862px', false];
        $onItsSide = ['812px', '126px', '', '662px', false];

        self::assertSame([
            'display' => [$upright, $onItsSide, $upright],
            'otherWay' => [$onItsSide, $upright, $onItsSide],
            // Neither is on the page any more: the middle
            'nothing' => [['210px', '', '', '1184px', true], ['410px', '', '', '784px', true], ['210px', '', '', '1184px', true]],
        ], self::$facts['menuLine']);
    }

    /**
     * In the iPad app the puzzle's page jumped to its top with the change of its columns, and put back afterwards the top was still
     * seen for a moment. Held tall it is never cut, and the row that stood at the top of the screen stands there again, 100 px from it
     */
    public function testThePuzzlesPageKeepsTheRowThatStoodAtTheTop(): void
    {
        $turned = static fn (array $turned, int $went, int $listens = 2): array => [
            'turned' => $turned,
            'finger' => 0,
            'went' => $went,
            'cuts' => 0,
            'pastTheEnd' => 0,
            'listening' => [$listens, 0],
            'watched' => 0,
        ];

        self::assertSame([
            'atOnce' => $turned([1600, 1900, 1600, 1900], 4),
            // As walked on an iPad: the first events still have the old place, the cut would come 90 ms later with `resize`
            'later' => $turned([1600, 1900, 1600, 1900], 4),
            'never' => $turned([1600, 1900, 1600, 1900], 4),
            // To the page's real end in one step, and once: it was asked for more in every frame
            'short' => $turned([700, 1200, 700, 1200], 4),
            'web' => $turned([1900, 1900, 1900, 1900], 0, 0),
            'phone' => [false, [0, 0]],
        ], self::$facts['puzzlePage']);
    }

    /**
     * In one column and in two: 1900 and 1600 px down, on a screen of 1200 px the long way
     */
    public function testThePageIsHeldTallOnlyForTheOtherColumnsAndOnlyForTheTurn(): void
    {
        self::assertSame([
            'rest' => ['', '3100px'],
            'turning' => ['', '3100px'],
            'turned' => ['2800px', ''],
            // A finger before the turn was over: let go of, and the row has its place
            'touched' => ['', 1900],
            // Turbo takes its copy
            'kept' => ['', ''],
            'top' => ['', ''],
            'refreshed' => ['', '3100px'],
            // Cut although it was held, put back
            'net' => [1600, 1],
            // To the top without a touch on the page, a second after the turn
            'clock' => 0,
        ], self::$facts['held']);
    }

    /**
     * Its bar slides away on a phone and a tablet upright. Turned on its side it stayed away until somebody scrolled
     */
    public function testTheBarOfTheEventsPageIsBackOnceTheTabletLiesOnItsSide(): void
    {
        // With the room the month heads leave for it
        $there = ['there', '20px'];
        $away = ['away', '0px'];
        $turn = static fn (array $before, array $after): array => ['before' => $before, 'after' => $after, 'listening' => [1, 0]];

        self::assertSame([
            'onItsSide' => array_fill(0, 2, $turn($away, $there)),
            'upright' => array_fill(0, 2, $turn($there, $there)),
            'phone' => array_fill(0, 2, $turn($away, $away)),
        ], self::$facts['eventsBar']);
    }

    /**
     * @param array{string, string} $beside
     * @param array{array{string, string}, array{string, string}} $onATablet
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function turns(array $beside, array $onATablet): array
    {
        $popover = static fn (array $at): array => ['open' => true, 'sheet' => false, 'modal' => 'false', 'at' => $at];
        $sheet = ['open' => true, 'sheet' => true, 'modal' => 'true', 'at' => ['', '']];
        // Nobody is told that a window opened or closed. An open one listens to the window and to the query, a closed one to nothing
        $turn = static fn (array $before, array $after): array => ['before' => $before, 'after' => $after, 'told' => 0, 'listening' => [2, 0]];

        return [
            'upright' => array_fill(0, 2, $turn($popover($beside), $sheet)),
            'onItsSide' => array_fill(0, 2, $turn($sheet, $popover($beside))),
            // Wide both ways: no query changes
            'tablet' => [$turn($popover($onATablet[0]), $popover($onATablet[1]))],
        ];
    }
}
