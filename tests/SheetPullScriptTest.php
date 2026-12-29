<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The sheet in the apps (docs/design-system/windows.md "The sheet in the apps"): a handle that is a button, one pull for the
 * player card and the windows (assets/sheet_pull.js, native_sheets.js), and what must never move with a finger. The scripts
 * run in jsdom under the real Stimulus and Bootstrap (tests/sheet-pull-harness.mjs); how it looks is seen on a phone only.
 */
final class SheetPullScriptTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    public function testAPullHasTheLimitsAndTheSpringOfThePlayerCard(): void
    {
        [$limits, $spring] = $this->scenarios(['limits', 'spring']);

        self::assertEquals([
            '97' => true,
            '96' => false,
            'flick 25' => true,
            'flick 24' => false,
            'slow 25' => false,
            'up' => false,
            'sideways' => false,
        ], $limits, 'Jan likes how the player card feels: its limits are the limits of every sheet');
        self::assertSame([
            'moved' => 'translateY(60px)',
            'back' => ['', 'transform 180ms ease-out'],
            'rest' => ['', ''],
            'atOnce' => 'none',
        ], $spring);
    }

    public function testAFlickIsMeasuredUntilTheFingerLifts(): void
    {
        [$flicks] = $this->scenarios(['flicks']);

        self::assertSame([
            'a steady 1 px/ms, its last step cut short (iPhone, recorded)' => true,
            'the same, then the finger rests for 50 ms' => false,
            '80 px slowly' => false,
            'faster and faster' => true,
            'down fast and up again' => false,
            'a page that hangs, two events' => true,
        ], $flicks);
    }

    public function testTheSheetGoesToTheFingerWithItsFirstMove(): void
    {
        [$oneMove] = $this->scenarios(['oneMove']);

        self::assertSame([
            'a flick' => ['translateY(52px)', true],
            'its smallest, 33 px' => ['translateY(25px)', true],
            '32 px' => ['translateY(24px)', false],
            'far enough, slowly' => ['translateY(97px)', true],
            '90 px slowly' => ['translateY(90px)', false],
            'one small move' => ['translateY(2px)', false],
            'a rest on the handle, then slowly' => ['translateY(52px)', false],
            'a rest on the handle, then a flick' => ['translateY(42px)', true],
            'down and up again in the next' => ['translateY(0px)', false],
            'the content, not at its top' => ['', false],
        ], $oneMove, 'What is seen is what counts: 96 px and 24 px of the sheet, which is 8 px behind the finger');
    }

    public function testWhereTheFingerLiftsCounts(): void
    {
        [$lifts] = $this->scenarios(['lifts']);

        self::assertSame([
            'a flick, lifted further down' => ['translateY(70px)', true],
            'one move, then further down' => ['translateY(12px)', true],
            'slowly, lifted 97 px down' => ['translateY(80px)', true],
            'slowly, lifted 96 px down' => ['translateY(80px)', false],
            'a flick told ahead of the finger (Android, recorded)' => ['translateY(93px)', true],
            'the same, 9 px ahead' => ['translateY(100px)', true],
            'the page heard it going back up' => ['translateY(72px)', false],
            'the same, lifted lower again' => ['translateY(72px)', false],
            'down fast, lifted on its way back up' => ['translateY(60px)', false],
            '100 px, lifted at 90' => ['translateY(100px)', false],
            'a page that hangs, lifted 1 px further' => ['translateY(92px)', true],
            'no move heard' => ['', false],
            'another finger lifts far down' => ['translateY(40px)', false],
        ], $lifts, 'A busy page misses the last moves of a flick: the sheet leaves, or springs back, from where it is seen');
    }

    public function testWhatIsDraggedItselfKeepsItsFinger(): void
    {
        [$theirs, $scrolled] = $this->scenarios(['theirs', 'scrolled']);

        self::assertSame([
            '#text' => true,
            '#range' => false,
            '#chart' => false,
            '#photo' => false,
            '#tile' => false,
            '#reorder' => false,
            '#line' => false,
            '#comment' => true,
            '#comment, typing' => false,
            '#note, scrolled' => false,
            'two fingers' => false,
        ], $theirs, 'A range, a chart, a row of photos, a tile to sort, the list behind ⋯, the field someone types in: the sheet stays');

        self::assertSame([
            'content' => ['moved' => '', 'kept' => false],
            'name' => true,
            'nameMoves' => 'translateY(40px)',
            'handleCloses' => true,
        ], $scrolled, 'Scrolled down only the handle and the name beside it hold the sheet');
    }

    public function testTheIphonesSwipeBackIsNotHeldByTheHandle(): void
    {
        [$swipes] = $this->scenarios(['swipeBack']);

        // [the page keeps the finger, the sheet closed by the pull]
        self::assertSame([
            'a browser' => [true, false],
            'Android' => [true, false],
            'the iPhone app' => [false, false],
            'not from the edge' => [true, false],
            'a pull from the edge' => [true, true],
            'a pull from the edge, sideways first' => [true, true],
            'a page of an online event' => [true, false],
        ], $swipes, 'A finger that is held never reaches the app, and its Back does not close the sheet');
    }

    public function testAWindowThatAsksForItIsASheet(): void
    {
        [$window, $asBefore, $closedWhileComing] = $this->scenarios(['window', 'asBefore', 'closedWhileComing']);

        self::assertSame([
            // The first stop of VoiceOver and TalkBack
            'first' => ['BUTTON', 'sheet-handle', 'Close'],
            'android' => true,
            'dim' => true,
            'tapCloses' => true,
            'dimGone' => true,
            'dimBack' => true,
            'handles' => 1,
            'coming' => false,
            // [still open, back in its place, its dim going]
            'refused' => [true, '', false],
        ], $window);

        self::assertSame(['handles' => 0, 'moved' => '', 'kept' => false, 'open' => true, 'shared' => [false, true, false], 'wide' => ['', true]], $asBefore, 'Without the word, and on a wide screen, a window is as before');
        self::assertSame([true, false, false], $closedWhileComing, 'The way in of a sheet is over with it: the next ordinary window has the dim of before');
    }

    public function testThePlayerCardGoesDownHoweverItIsClosed(): void
    {
        [$card, $under, $onlineEvent, $browser] = $this->scenarios(['card', 'under', 'cardOfAnOnlineEvent', 'browser']);

        self::assertSame([
            'first' => ['sheet-handle', 'Close'],
            'focus' => true,
            // [open for everybody, gone for the eyes, the focus]
            'goesDown' => [false, false, 'anna'],
            'next' => [true, '/card/tom', 1],
            'stays' => true,
            'pulled' => ['translateY(97px)', false, false, ''],
            'gone' => [true, null],
            'short' => [true, 'transform 180ms ease-out'],
            'escape' => true,
            'still' => true,
        ], $card);
        self::assertSame(['closed' => [false, true], 'dim' => true, 'after' => true, 'cardClosed' => true], $under, 'A pull closes only the upper one');
        self::assertSame(['handle' => true, 'beside' => true, 'escape' => true, 'pull' => false, 'pulled' => true, 'oneMove' => ['translateY(0px)', true], 'lifts' => true], $onlineEvent, 'The pages of online events stay as they are until 28 February 2027: only a pull slides');
        self::assertSame(['handles' => 0, 'atOnce' => true, 'pulled' => [false, false], 'gone' => true], $browser, 'The website stays as it was');
    }

    public function testTheDarkBehindItGetsLighterWithThePull(): void
    {
        // [while it is pulled, how it goes from there, what is left on the element]
        $untouched = [['', ''], [], ['', '']];
        [$dim] = $this->scenarios(['dim']);

        self::assertEqualsWithDelta([
            'back' => [['0.30000000000000004', 'none'], [[0.3, 0.4, 180, 'none', 'over']], ['', '']],
            'taken' => [['0.30000000000000004', 'none'], [], ['', '']],
            'under' => $untouched,
            'refused' => [['0.2', 'none'], [[0.2, 0.4, 180, 'none', 'over']], ['', '']],
            'closes' => [['0.2', 'none'], [[0.2, 0, 180, 'forwards', 'over']], ['', '']],
            'closed' => true,
            'held' => '0.30000000000000004',
            'shutWhileHeld' => ['', ''],
            'resultsDesk' => $untouched,
            'still' => [['0.30000000000000004', 'none'], [], ['', '']],
            'iPhoneApp' => $untouched,
            'browser' => [['0.5', 'none'], [[0.5, 0, 180, 'forwards', 'over']], ['', '']],
            'onlineEvent' => $untouched,
        ], $dim, 0.0001, 'A quarter down is a quarter lighter, and Bootstrap gets its element back clean for the next window');
    }

    public function testTheFiltersAndAnAchievementHaveTheSameDark(): void
    {
        [$dim] = $this->scenarios(['dimOfTheirOwn']);

        self::assertEqualsWithDelta([
            'filters' => [[0.3, [[0.3, 0.4, 300, 'ease-in-out', 'over']], true, ''], [0.2, [[0.2, 0, 300, 'ease-in-out', 'over']], true, ''], false],
            // Its window goes in Bootstrap's own time, and the dark with it
            'achievement' => [[0.3, [[0.3, 0.4, 300, 'ease', 'over']], true, ''], [0.2, [[0.2, 0, 300, 'ease', 'over']], false, ''], false],
        ], $dim, 0.0001, 'It takes as long as its sheet');
    }

    public function testTheSheetGoesFromTheHeightOfItsShapesToItsOwnInOneMovement(): void
    {
        self::assertSame(
            [
                ['lower' => ['704px', '425px', 180], 'same' => null, 'higher' => ['428px', '472px', 180], 'wide' => null, 'still' => null],
                ['app' => ['Anna', [['428px', '384px']], 'its own'], 'browser' => ['Anna', [], 'its own'], 'onlineEvent' => ['Anna', [], 'its own']],
            ],
            $this->scenarios(['settles', 'cardSettles']),
        );
    }

    public function testThePagesSayWhichWindowsAreSheets(): void
    {
        self::assertStringContainsString(' data-sheet="look">', $this->read('templates/puzzle_result/_modal.html.twig'));
        self::assertSame(
            1,
            preg_match('/<div[^>]*data-online-control-target="endDialog"[^>]*>/', $this->read('templates/online_rounds/control.html.twig'), $endTheRound),
        );
        self::assertStringNotContainsString('data-sheet', $endTheRound[0], '"End the round": no handle and no pull, a finger must never close it by accident');
        self::assertStringContainsString(
            '><button type="button" class="sheet-handle" aria-label="{{ \'forms.close\'|trans }}"></button></template>',
            $this->read('templates/base.html.twig'),
        );
    }

    /**
     * docs/features/puzzle-card.md "The tap": the same script opens the puzzle's card
     */
    public function testATapOnAPuzzleOpensItsCard(): void
    {
        [$puzzle, $links] = $this->scenarios(['puzzle', 'puzzleLink']);

        self::assertSame([
            'opened' => [true, '/card/harbour', 'puzzle-card-name'],
            'waits' => ['Harbour', '500 pieces', '/harbour?people=2', '/add/harbour'],
            'row' => true,
            'two' => ['box has-two-lines', 'numbers'],
            'picture' => [['https://msp.test/box.jpg', 72, 54]],
            'address' => '/harbour?people=2',
            'underTheViewer' => true,
            // No ring after a tap, one for the keyboard
            'focusAfterTheViewer' => ['Big', true],
            'focusAfterAKey' => ['Big', false],
            'sameRow' => [false, 'harbour-picture', false],
            'under' => [['numbers', 'box'], true, null],
            'covered' => 'https://msp.test/moon.jpg',
            'none' => [['numbers'], 'is-empty', false, 1],
            'person' => [true, null, '/card/anna', 'players-card-name'],
        ], $puzzle);
        self::assertSame([
            'tap' => false,
            'ctrl' => true,
            'cmd' => true,
            'shift' => true,
            'middle' => true,
            // The pages of online events stay as they are; a person's card opens there already
            'onlineEvent' => true,
            'personThere' => true,
            'noWaitingCard' => true,
        ], $links);
    }

    /**
     * docs/features/puzzle-card.md "On Home": one card of the feed holds several puzzles, a busy player's covers and their rows
     */
    public function testOnHomeTheNearestRowIsThePuzzles(): void
    {
        self::assertSame([[
            'cover' => ['/card/bay', 'https://msp.test/bay.jpg', ['other-cover']],
            'row' => [true, '/card/hill', ['hill-row']],
        ]], $this->scenarios(['feed']));
    }

    public function testThePuzzlesCardIsPulledLikeThePlayersCard(): void
    {
        self::assertSame([[
            'handle' => 'sheet-handle',
            'short' => true,
            'pulled' => ['translateY(97px)', false, false],
            'gone' => [true, null, false],
            'settles' => [['428px', '472px']],
        ]], $this->scenarios(['puzzlePulled']));
    }

    public function testTheStyleGoesAsLongAsTheScript(): void
    {
        $style = $this->read('assets/styles/_sheet.scss');

        self::assertSame(1, preg_match('/const SLIDE_MS = (\d+);/', $this->read('assets/sheet_pull.js'), $script));
        self::assertSame(1, preg_match('/^\$sheet-leaves: \.(\d+)s;/m', $style, $leaves));
        self::assertSame((int) $script[1], (int) $leaves[1] * 10);
        self::assertDoesNotMatchRegularExpression('/\d[sl]?vh\b/', $style, 'In the iPhone app it counts what lies behind the bars: a tall sheet had its handle there');
        self::assertStringContainsString('$sheets-have-a-cross: false !default;', $style, 'The one switch that brings the × back on every sheet');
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

        $process = new Process([$node, __DIR__ . '/sheet-pull-harness.mjs']);
        $process->setInput(json_encode($scenarios, JSON_THROW_ON_ERROR));
        $process->setTimeout(90);
        $process->mustRun();

        /** @var list<array<array-key, mixed>> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($scenarios), $facts);

        return $facts;
    }
}
