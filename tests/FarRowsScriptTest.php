<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A big collection whose page has only its first rows (docs/design-system/long-lists.md): assets/far_rows.js with the real
 * controllers of the page in jsdom (tests/far-rows-harness.mjs). What the server sends is CollectionWindowTest's and
 * CollectionListAnswersTest's.
 */
final class FarRowsScriptTest extends TestCase
{
    public function testMoreRowsAreFetchedWhenTheyAreToBeSeen(): void
    {
        $facts = $this->scenario('more');

        self::assertSame('1..50 (50)', self::at($facts, 'before', 'rows'), 'The first rows can be used before the list is known.');
        self::assertSame(['50 of 180', '180 puzzles'], [self::at($facts, 'known', 'end'), self::at($facts, 'known', 'count')]);
        self::assertSame(['1..100 (100)', '100 of 180', true, 51], [self::at($facts, 'more', 'rows'), self::at($facts, 'more', 'end'), self::at($facts, 'more', 'taken'), self::at($facts, 'more', 'focus')]);
        // "Show all" does not bring everything at once, and the page never has more than 150
        self::assertSame(['1..150 (150)', null, null], [self::at($facts, 'all', 'rows'), self::at($facts, 'all', 'end'), self::at($facts, 'all', 'waits')]);
        // The end of the list, and the row with the focus between its neighbours
        self::assertSame(['100..180 (53)', null], [self::at($facts, 'near', 'rows'), self::at($facts, 'near', 'waits')]);
        // Every row once, drawn like those that are there ("Display")
        self::assertSame(['data', '51..100 (50) off', '101..150 (50) off', '151..180 (30) off'], $facts['asked']);
        // The lines behind ⋯: once each however many answers came, and every row has the page's numbers
        self::assertSame(3, $facts['lines']);
        self::assertSame(['1 0', '1 2', '1 0', '1 2'], $facts['numbers']);
    }

    public function testTheScriptAndTheStylesPutTwoRowsInALineFromTheSameWidthOn(): void
    {
        self::assertSame(1, preg_match('~^\$puzzle-rows-two: (\d+px);~m', (string) file_get_contents(__DIR__ . '/../assets/styles/_variables.scss'), $styles));
        self::assertStringContainsString("const TWO_IN_A_LINE = '(min-width: {$styles[1]})';", (string) file_get_contents(__DIR__ . '/../assets/rows_window.js'));
    }

    public function testASearchFindsRowsThatAreNotInThePage(): void
    {
        $facts = $this->scenario('search');

        self::assertSame(['1..50 (50)', '1 puzzle', false], [self::at($facts, 'meanwhile', 'rows'), self::at($facts, 'meanwhile', 'count'), self::at($facts, 'meanwhile', 'nothingFound')], 'The old rows stay until the new ones are there.');
        self::assertSame('398..398 (1)', self::at($facts, 'found', 'rows'));
        self::assertSame([['ids' => [398], 'boxes' => 0, 'display' => 'off']], self::at($facts, 'found', 'asked'));
        // Rows that were there a moment ago need no question
        self::assertSame(['1..50 (50)', []], [self::at($facts, 'cleared', 'rows'), self::at($facts, 'cleared', 'asked')]);
        self::assertTrue(self::at($facts, 'nothing', 'nothingFound'));
        self::assertSame(['134 puzzles', '50 of 134', '?solved=1'], [self::at($facts, 'solved', 'count'), self::at($facts, 'solved', 'end'), self::at($facts, 'solved', 'address')]);

        self::assertSame([397], $this->scenario('typing')['rows'], 'Only the last thing typed counts.');
    }

    public function testRowsInAWrongOrderAreNeverSeen(): void
    {
        $order = $this->scenario('order');

        self::assertTrue(self::at($order, 'before', 'rowsHidden'));
        self::assertSame('waiting', self::at($order, 'before', 'waits'));
        self::assertTrue(self::at($order, 'before', 'listIsSeen'), 'What the page hid itself (detail.html.twig) is given back.');
        self::assertSame([400], $order['firstRowsSeen']);
        self::assertSame(['400..351 (50)', false], [self::at($order, 'after', 'rows'), self::at($order, 'after', 'rowsHidden')]);

        $address = $this->scenario('address');

        self::assertSame([true, null, false], [self::at($address, 'before', 'rowsHidden'), self::at($address, 'before', 'count'), self::at($address, 'before', 'nothingFound')]);
        self::assertSame(['?brand=Trefl&q=puzzle', '?brand=Trefl&q=puzzle'], [$address['kept'], self::at($address, 'after', 'address')]);
        self::assertSame(['Trefl', '200 puzzles', '1..99 (50)'], [self::at($address, 'after', 'brand'), self::at($address, 'after', 'count'), self::at($address, 'after', 'rows')]);
        self::assertSame([['Ravensburger (200)', 'Trefl (200)'], [null, '/trefl.png']], [self::at($address, 'after', 'brands'), self::at($address, 'after', 'logos')], 'The logo comes with the page, the brands with the data');
    }

    /** "Solved puzzles" (Services\SolvedWindow): its rows have names of their own */
    public function testARowOfTheSolvedPuzzlesThatIsNotInThePageIsDrawnAnew(): void
    {
        self::assertSame(['before' => [], 'after' => [5, 300], 'seen' => [400], 'again' => "adam\n", 'count' => '1 puzzle'], $this->scenario('solvedList'));
    }

    /** The wishlist (Services\WishlistWindow): its rows have names of their own */
    public function testAWishThatIsNotInThePageLeavesTheList(): void
    {
        $facts = $this->scenario('wishlist');
        self::assertSame([[300], ['count' => '399 puzzles', 'found' => []]], [$facts['before'], $facts['gone']]);
        self::assertSame(['count' => '400 puzzles', 'found' => [300]], $facts['back']);
    }

    /** "Unsolved puzzles" (Services\UnsolvedWindow): borrowed and one's own of the same puzzle, one of them far from the page */
    public function testTwoRowsOfOnePuzzleAreTwoRows(): void
    {
        $facts = $this->scenario('twoRowsOfOnePuzzle');
        $pair = static fn (int $ticked): array => ['numbers' => [300, 300], 'keys' => ['borrowed', 'own'], 'ticked' => $ticked, 'count' => '2 puzzles'];
        self::assertSame(['first' => [300, 1, 2], 'count' => '2 puzzles', ...$pair(0)], $facts['both']);
        // A tick is about the puzzle
        self::assertSame(['selected' => 1, ...$pair(2)], $facts['one']);
        self::assertSame([4, 400], [$facts['range'], $facts['all']]);
        self::assertSame([['own'], ['borrowed']], $facts['changed']);
        self::assertSame(['count' => '1 puzzle', 'selected' => 1, 'numbers' => [300], 'keys' => ['own'], 'ticked' => 1], $facts['returned']);
        self::assertSame(['count' => '1 puzzle', 'first' => 300, 'numbers' => [300], 'keys' => ['borrowed'], 'ticked' => 0], $facts['kept']);
        self::assertSame(['selected' => 0, 'numbers' => [300], 'keys' => ['own'], 'ticked' => 0, 'count' => '1 puzzle'], $facts['untouched']);
    }

    /** "Remember my filters": the first picture is the filtered one, here too */
    public function testFiltersFromLastTimeAreThereBeforeTheFirstRows(): void
    {
        $facts = $this->scenario('remembered');

        self::assertSame([true, 'waiting', null, true], [self::at($facts, 'before', 'rowsHidden'), self::at($facts, 'before', 'waits'), self::at($facts, 'before', 'count'), self::at($facts, 'before', 'listIsSeen')]);
        self::assertSame(['1,7,13'], $facts['firstRowsSeen'], 'Never the first rows of the whole list');
        self::assertSame([true, true], [self::at($facts, 'before', 'saysLastTime'), self::at($facts, 'after', 'saysLastTime')], 'The line keeps its place while the list comes');
        self::assertSame(['67 of 400 puzzles', 'Trefl', 'brand=Trefl&solved=1'], [self::at($facts, 'after', 'count'), self::at($facts, 'after', 'brand'), self::at($facts, 'after', 'kept')]);
        self::assertSame(['brand' => 'Trefl', 'address' => '?brand=Trefl&solved=1', 'count' => '67 of 400 puzzles'], $facts['redirected']);
        // The brand is in its field only once the list is known: a filter changed before that does not lose it
        self::assertSame('brand=Trefl&solved=1', $facts['early']);
        self::assertSame(['kept' => 'brand=Trefl&solved=0', 'address' => '?brand=Trefl&solved=0'], $facts['late']);
    }

    public function testWithoutTheListThePageStaysUsableAndNeverSaysNothingFound(): void
    {
        $facts = $this->scenario('noList');

        foreach (['offline' => false, 'serverError' => false, 'closed' => true, 'otherVersion' => true] as $case => $isOutOfDate) {
            foreach (['at', 'typed'] as $moment) {
                self::assertFalse(self::at($facts, $case, $moment, 'nothingFound'), $case);
                self::assertFalse(self::at($facts, $case, $moment, 'rowsHidden'), $case);
                self::assertSame([$isOutOfDate ? null : 'failed', $isOutOfDate], [self::at($facts, $case, $moment, 'waits'), self::at($facts, $case, $moment, 'outOfDate')], $case);
                // The link to the next part of the list
                self::assertNotNull(self::at($facts, $case, $moment, 'end'), $case);
            }

            self::assertNull(self::at($facts, $case, 'typed', 'count'), "{$case}: no number of a list nobody knows.");
            self::assertSame(1, self::at($facts, $case, 'found'), "{$case}: the search still finds a row that is here.");
            self::assertTrue(self::at($facts, $case, 'linkWorks'), $case);
        }

        self::assertSame(['400..400 (1)', '1 puzzle', null], [self::at($facts, 'again', 'rows'), self::at($facts, 'again', 'count'), self::at($facts, 'again', 'waits')], '"Try again" keeps what was typed.');
    }

    public function testRowsThatDoNotComeCanBeAskedForAgain(): void
    {
        $facts = $this->scenario('noRows');

        self::assertSame(['1..50 (50)', 'failed', false], [self::at($facts, 'more', 'rows'), self::at($facts, 'more', 'waits'), self::at($facts, 'more', 'wheel')]);
        self::assertSame(['1 puzzle', false, 'failed'], [self::at($facts, 'typed', 'count'), self::at($facts, 'typed', 'nothingFound'), self::at($facts, 'typed', 'waits')]);
        self::assertSame(['399..399 (1)', null], [self::at($facts, 'again', 'rows'), self::at($facts, 'again', 'waits')]);
    }

    public function testChangesReachRowsThatAreNotInThePage(): void
    {
        $facts = $this->scenario('changes');

        self::assertSame(['398 puzzles', '50 of 398'], [self::at($facts, 'moved', 'count'), self::at($facts, 'moved', 'end')]);
        self::assertSame([301], $facts['renamed']);
        self::assertSame([5], $facts['redrawn'], 'What a card drawn anew does not say is still known.');
        self::assertSame(['397 puzzles', false], [self::at($facts, 'taken', 'count'), self::at($facts, 'taken', 'has')]);
        self::assertSame(['398 puzzles', 5], [self::at($facts, 'back', 'count'), self::at($facts, 'back', 'at')], 'Undo: at its old place.');

        // Taken off in another window: the server leaves the rows out
        $left = $this->scenario('leftMeanwhile');
        self::assertSame([false, '118 puzzles', '1..102 (100)'], [$left['has60'], $left['count'], $left['rows']]);

        // An answer older than a change is not used
        self::assertSame(['asked' => 2, 'rows' => '1..100 (100)'], $this->scenario('changedMeanwhile'));
    }

    public function testTheOwnersCommentsAreFoundOnRowsThatAreNotInThePage(): void
    {
        self::assertSame([
            'before' => [[5, 300], [390]],
            'after' => [[300], [], [5, 390]],
            'count' => '2 puzzles',
        ], $this->scenario('ownWords'));
    }

    public function testThePageToPrintGetsThePuzzlesOfTheMoment(): void
    {
        $facts = $this->scenario('print');

        self::assertSame(['', ''], [$facts['early'], $facts['plain']], 'Nothing chosen, or not known yet: the whole list in its own order.');
        // "big box" stands first by name, with both of its puzzles
        self::assertSame([400, 400, [2, 120, 400, 399]], $facts['byName']);
        self::assertSame([200, true], $facts['filtered']);
        self::assertSame('none', $facts['nothing'], 'An empty list, not the whole one.');
    }

    public function testAStreamThatSaysOnlyHowAPuzzleLooks(): void
    {
        $facts = $this->scenario('looks');

        foreach (['mark', 'statuses', 'menu', 'loan'] as $stream) {
            self::assertSame([5], self::at($facts, $stream, 'fetched'), "{$stream}: a row that was put aside does not come back as it was.");
            self::assertSame(['solved', 4], [self::at($facts, $stream, 'mark'), self::at($facts, $stream, 'position')], $stream);
            // The streams of one answer ask once, and the filter knows it before the row is there
            self::assertSame([1, '135 puzzles'], [self::at($facts, $stream, 'data'), self::at($facts, $stream, 'count')], $stream);
        }

        self::assertSame([0, []], [self::at($facts, 'chip', 'data'), self::at($facts, 'chip', 'fetched')], 'Nothing the list says.');

        foreach (['_row_mark_stream', '_status_toggles_stream', '_dropdown_actions_stream'] as $template) {
            preg_match_all('/<turbo-stream [^>]*targets="([^"]+)"/', (string) file_get_contents(__DIR__ . "/../templates/puzzle/{$template}.html.twig"), $streams);
            self::assertNotSame([], $streams[1], $template);

            foreach ($streams[1] as $targets) {
                self::assertMatchesRegularExpression('/\.puzzle-[a-z-]+-\{\{ puzzle_id }}$/', $targets, 'The name far_rows.js knows a puzzle by.');
            }
        }
    }

    public function testTheListIsAskedForOnceMoreWithoutAnybodyNoticing(): void
    {
        $facts = $this->scenario('renewal');

        self::assertSame($facts['before'], $facts['failed'], 'It did not come: nothing is said, everything stays.');
        self::assertSame([false, '399 puzzles', '101 of 399'], [self::at($facts, 'after', 'has10'), self::at($facts, 'after', 'count'), self::at($facts, 'after', 'end')]);
        self::assertSame([true, 1, [1, 'box', 2, 120]], [self::at($facts, 'after', 'sameCard'), self::at($facts, 'after', 'ticked'), self::at($facts, 'after', 'boxIsOpen')]);
    }

    public function testUndoOfARowThatWasNotInThePageAsksForAnotherPage(): void
    {
        self::assertSame(['has' => false, 'count' => '399 puzzles', 'isPutBack' => false], $this->scenario('undoWithoutCard'));
    }

    public function testTryAgainHasItsOwnSecondBeforeTheGreyShapes(): void
    {
        self::assertSame(['failed' => 'failed', 'again' => ['rowsHidden' => false, 'now' => false], 'after' => [398]], $this->scenario('lateShapes'));
    }

    public function testABoxWhosePuzzlesAreFarApart(): void
    {
        $facts = $this->scenario('box');

        self::assertSame(['rows' => [1, 'box', 3, 4], 'count' => '400 puzzles', 'end' => '51 of 400'], $facts['closed']);
        self::assertSame([1, 'box', 2, 120, 3], $facts['open']);
        self::assertSame([1, 'box', 3, 4], $facts['again']);
        self::assertSame(['rows' => ['box'], 'count' => '2 puzzles'], $facts['named']);
        self::assertSame([120], $facts['alone']);
        self::assertFalse($facts['apart'], 'By difficulty every puzzle stands alone.');
    }

    public function testTicksMeanTheWholeListAndStay(): void
    {
        $facts = $this->scenario('selection');

        self::assertSame(1, $facts['away']);
        self::assertSame(['selected' => 2, 'ticked' => true], $facts['back']);
        self::assertSame([134, true, 100], [$facts['all'], $facts['everyTicked'], $facts['rows']]);
    }

    public function testBackKeepsTheHeightUntilTheOpenedRowsAreThere(): void
    {
        $facts = $this->scenario('back');

        self::assertSame(['1..50 (50)', false, '9000px'], [self::at($facts, 'before', 'rows'), self::at($facts, 'before', 'rowsHidden'), self::at($facts, 'before', 'height')]);
        self::assertSame(['1..150 (150)', '150 of 400', ''], [self::at($facts, 'after', 'rows'), self::at($facts, 'after', 'end'), self::at($facts, 'after', 'height')]);
    }

    public function testBackPutsTheRowBackNotThePixel(): void
    {
        $facts = $this->scenario('place');

        self::assertSame([['msp-far-rows:visit-1:/en/collection/1', ['height' => 5080, 'row' => '01a00000-0000-7000-8000-000000000031', 'top' => -40], '1..43 (43)', ['16..43 (28)', 1500, '', false]]], $facts['kept'], "The browser's own Back: kept under the list's address.");
        // 30 rows above it, each 5 and then 7 px higher than before
        self::assertSame([-40, -40], self::at($facts, 'back', 'at'));
        self::assertSame(['data'], self::at($facts, 'back', 'together'), 'Rows the page came with are not asked for.');
        // Row 29 stands at the upper edge then and stays there; row 31 grows away from it
        self::assertSame([110, 114], self::at($facts, 'moved', 'at'), 'Somebody moved the page meanwhile: it stays with what is there.');
        // Back to the 700th of 1,000 rows: the rows around it, not the 700 before it
        self::assertSame([700, -40], $facts['deep']);
        self::assertSame(['data', '660..747 (88)'], $facts['together'], 'Asked for together with the list.');
        self::assertLessThanOrEqual(100, $facts['asked']);
    }

    public function testWhatThePageHoldsDoesNotGrowWithTheList(): void
    {
        $facts = $this->scenario('bounded');
        $most = $facts['most'];
        self::assertIsArray($most);

        // 5,000 puzzles, all of them shown, scrolled through on a phone's screen
        self::assertLessThanOrEqual(150, $most['rows']);
        self::assertLessThanOrEqual(150 * 5 + 50, $most['elements']);
        self::assertLessThanOrEqual(100, $facts['shelf'], 'Neither do the rows kept for a quick way back.');
        self::assertSame(537, self::at($facts, 'start', 'height'), 'The scroll bar is as long as the whole list (thousands of pixels).');
        self::assertSame([false, false, false, false, false], $facts['blank'], 'Wherever somebody stops there are rows.');
        self::assertTrue($facts['inOrder']);
        self::assertSame([true, true, true, true, true], $facts['positions'], 'A screen reader hears the place in the list, not in the page.');
    }

    public function testNothingJumpsWhileSomebodyScrolls(): void
    {
        $facts = $this->scenario('steady');

        self::assertGreaterThan(50, $facts['steps']);
        self::assertSame([], $facts['jumps'], 'Rows higher than expected come in above the screen: what is read stays where it is.');
        self::assertSame(0, $facts['whileMoving'], 'A page a script moves stops the fling of a finger on an iPhone.');
        self::assertSame(0, $facts['still']);
    }

    public function testARowSomebodyIsInStaysInThePage(): void
    {
        $facts = $this->scenario('held');

        self::assertSame(103, self::at($facts, 'focused', 'focus'));
        self::assertSame([102, 103, 104], self::at($facts, 'focused', 'rows'), 'With its neighbours: Tab goes on from there.');
        self::assertFalse($facts['left']);
    }

    public function testUndoFromAfarMovesNothing(): void
    {
        $facts = $this->scenario('undoFromAfar');

        self::assertSame([[702, -30], '999 puzzles'], $facts['away']);
        self::assertSame([[702, -30], '1000 puzzles'], $facts['back']);
        self::assertTrue($facts['order']);
        self::assertSame([0, 702], [$facts['neighbours'], $facts['focus']], 'None of its neighbours is in the page: the keys go on from the screen.');
    }

    public function testRowsOfALineComeAndGoTogether(): void
    {
        $facts = $this->scenario('lines');

        self::assertSame([1, 0], $facts['whole'], 'Two rows in a line on a computer: never one of them alone.');
        self::assertSame(597, $facts['between'], 'Shift ticks also the rows between that are not in the page.');
        self::assertSame(0, $facts['turned'], 'A phone turned: the row at the upper edge stays.');
    }

    /**
     * WebKit often sends `resize` before the media query has its new answer, and nothing after it. In the second case of each the styles
     * wait for it too. `laid`: how often the list was laid anew, twice only when the second event brings another answer
     */
    public function testATurnedTabletKeepsTheRowWhicheverEventComesFirst(): void
    {
        $facts = static fn (int $laid, int $high): array => ['atOnce' => 0, 'moved' => 0, 'laid' => $laid, 'whole' => true, 'high' => $high, 'listening' => [1, 0]];

        self::assertSame([
            'upright' => [$facts(2, 100_000), $facts(2, 100_000), $facts(1, 100_000)],
            'onItsSide' => [$facts(2, 65_000), $facts(2, 65_000), $facts(1, 65_000)],
        ], $this->scenario('turnedTablet'));
    }

    public function testTheButtonNamesTheOrderTheRowsStandIn(): void
    {
        $facts = $this->scenario('button');

        // The list did not come: the page's own rows in the page's own order. The chosen one is not forgotten
        self::assertSame(['button' => '', 'first' => 1, 'remembered' => 'name'], $facts['refused']);
        self::assertSame('name', $facts['asking']);
        self::assertSame(['button' => 'name', 'first' => 400, 'remembered' => 'name'], $facts['again']);
        // An order chosen then asks for the list
        self::assertSame(['button' => '', 'first' => 1, 'remembered' => 'name'], $facts['tapped']);
        self::assertSame(['button' => 'name', 'first' => 400, 'remembered' => 'name'], $facts['taken']);
        // Only its rows did not come: no row of another order stands there
        self::assertSame(['button' => 'name', 'rows' => 0, 'waits' => 'failed'], $facts['rows']);
    }

    // Narrower than the grey shapes, a piece of them looked out beside the words, and Safari cut the shapes at its edge
    public function testThePlaceOfTheGreyShapesIsAsWideAsTheRows(): void
    {
        $styles = (string) file_get_contents(__DIR__ . '/../assets/styles/_loading.scss');

        self::assertMatchesRegularExpression('/^\.ls-far > \.ls \{(?:(?!^\}).)*max-width: 575\.98px\) \{\s*@include edge-to-edge;/ms', $styles);
    }

    // At the top of a list the shapes begin half way down the screen, and their lower edge with the words was below it
    public function testTheWordsAfterTenSecondsStandOnTheScreen(): void
    {
        $styles = (string) file_get_contents(__DIR__ . '/../assets/styles/_loading.scss');

        self::assertMatchesRegularExpression('/^\.ls-far > \.ls \{(?:(?!^\}).)*> \.ls-slow \{\s*position: sticky;/ms', $styles);
    }

    public function testARowNeverStandsAloneInALineOfTwo(): void
    {
        self::assertSame(['isAlone' => false, 'came' => true], $this->scenario('half'));
    }

    public function testTheRowsThatStoodFirstAreAskedForTogetherWithTheList(): void
    {
        $facts = $this->scenario('early');
        $asked = static fn (string $visit): array => [self::at($facts, $visit, 'together'), self::at($facts, $visit, 'all')];

        self::assertSame([['data'], ['data', 50]], $asked('never'), 'The first time nobody knows them.');
        self::assertSame([['data', 50], ['data', 50]], $asked('again'), 'One wait.');
        self::assertSame('400..351 (50)', self::at($facts, 'again', 'rows'));
        // Only a guess: the list decides
        self::assertSame([['data', 50], ['data', 50, 1]], $asked('changed'));
        self::assertSame('200..351 (50)', self::at($facts, 'changed', 'rows'));
        self::assertSame([['data', 50], ['data', 50, 50]], $asked('lost'), 'They did not come: asked for once the list is known.');
        self::assertSame([['data'], ['data', 50]], $asked('rubbish'));
        self::assertSame([null, null], [self::at($facts, 'changed', 'waits'), self::at($facts, 'lost', 'waits')]);
        self::assertSame([['data', 50], ['data', 50, 'data', 50]], $asked('meanwhile'), 'Older than a change: both are asked for once more.');
        self::assertSame('lent', self::at($facts, 'meanwhile', 'mark'), 'The row as it is now, not as it came.');
        self::assertSame([['data', 50], ['data', 50, 'data', 50]], $asked('left'));
        self::assertSame('399 puzzles', self::at($facts, 'left', 'count'), 'Taken off while the list was on its way: it stays off.');
        self::assertSame([50], $facts['typed'], 'What a word somebody typed finds is not written down.');
    }

    public function testRowsThatDoNotComeWhileSomebodyScrollsAreAskedForFurtherOn(): void
    {
        $facts = $this->scenario('lostOnTheWay');

        self::assertSame(['', 'failed'], [self::at($facts, 'lost', 'rows'), self::at($facts, 'lost', 'waits')]);
        self::assertSame(0, $facts['same'], 'The same rows only with "Try again".');
        self::assertNull(self::at($facts, 'further', 'waits'));
        self::assertNotSame('', self::at($facts, 'further', 'rows'));
    }

    /**
     * @param array<string, mixed> $facts
     */
    private static function at(array $facts, string ...$path): mixed
    {
        $at = $facts;

        foreach ($path as $name) {
            self::assertIsArray($at);
            self::assertArrayHasKey($name, $at);
            $at = $at[$name];
        }

        return $at;
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $name): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/far-rows-harness.mjs']);
        $process->setInput((string) json_encode([$name], JSON_THROW_ON_ERROR));
        $process->setTimeout(120);
        $process->mustRun();

        /** @var array<string, array<string, mixed>> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $facts[$name];
    }
}
