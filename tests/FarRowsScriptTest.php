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
        // "Show all" does not bring everything at once
        self::assertSame(['1..150 (150)', null, 'waiting'], [self::at($facts, 'all', 'rows'), self::at($facts, 'all', 'end'), self::at($facts, 'all', 'waits')]);
        self::assertSame(['1..180 (180)', null], [self::at($facts, 'near', 'rows'), self::at($facts, 'near', 'waits')]);
        // Every row once, drawn like those that are there ("Display")
        self::assertSame(['data', '51..100 (50) off', '101..150 (50) off', '151..180 (30) off'], $facts['asked']);
        // The lines behind ⋯: once each however many answers came, and every row has the page's numbers
        self::assertSame(3, $facts['lines']);
        self::assertSame(['1 0', '1 2', '1 0', '1 2'], $facts['numbers']);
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

    public function testAStreamThatSaysOnlyHowAPuzzleLooks(): void
    {
        $facts = $this->scenario('looks');

        foreach (['mark', 'statuses', 'menu'] as $stream) {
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
        $row = 'library-collection-01a00000-0000-7000-8000-000000000031';

        self::assertSame([['msp-far-rows:visit-1:/en/collection/1', ['extent' => 50, 'height' => 5080, 'row' => $row, 'top' => -40]]], $facts['kept'], "The browser's own Back: kept under the list's address.");
        // 30 rows above it, each 5 and then 7 px higher than before
        self::assertSame([3540 + 30 * 5, 3540 + 30 * 7], $facts['back']);
        self::assertSame([3540, 3540], $facts['moved'], 'Somebody moved the page meanwhile: it stays there.');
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
