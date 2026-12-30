<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Moving puzzles from a long list, step by step: nothing moves but what is touched (docs/design-system/windows.md "A window
 * that stands still"). Here the order of things, in jsdom; the places are measured in a browser (window-stands-still-frames.mjs).
 *
 * @phpstan-type Look array{open: bool, layout: string, titles: list<string>, focus: string}
 * @phpstan-type Facts array{
 *     window: array{atOnce: Look, waiting: Look, there: Look, opened: int, left: int},
 *     others: array{atOnce: bool, later: bool, titles: list<string>},
 *     closedBefore: array{closed: bool, again: list<string>},
 *     answer: array{order: list<string>},
 *     noWindow: array{first: list<string>, meanwhile: list<string>, end: list<string>},
 *     header: array{withKeyboard: list<bool>, closed: bool, lowBefore: bool},
 *     list: array{atOnce: list<string>, typing: list<string>, closing: int, mouse: list<string>},
 *     slow: array{first: list<string>, late: list<string>, again: list<string>, there: list<string>, failed: bool, afterwards: list<string>, sent: list<string>},
 *     quick: array{mouse: string, finger: string},
 *     refused: array<string, array{string, int, int}>,
 *     words: array{before: string, one: string, two: string},
 * }
 */
final class WindowStandsStillTest extends TestCase
{
    /** @var Facts|null */
    private static null|array $facts = null;

    public function testTheWindowItsButtonKnowsOpensWithTheTapAndOnlyOnce(): void
    {
        ['window' => $window, 'others' => $others, 'closedBefore' => $closed] = self::facts();

        self::assertSame(['Waiting'], $window['atOnce']['titles'], 'the waiting window stands in it with the tap');
        self::assertSame($window['atOnce']['layout'], $window['waiting']['layout']);
        self::assertTrue($window['waiting']['open']);
        self::assertSame(['Move 3 puzzles'], $window['there']['titles'], 'one title, never both');
        self::assertStringContainsString('modal-dialog-scrollable', $window['there']['layout']);
        self::assertSame('title', $window['there']['focus'], 'a screen reader hears what the window is about');
        self::assertSame(1, $window['opened']);
        self::assertSame(0, $window['left']);

        self::assertSame(['atOnce' => false, 'later' => true, 'titles' => []], $others, 'every other window waits as before');
        self::assertSame(['closed' => false, 'again' => ['Waiting']], $closed);
    }

    public function testWhatChangesOnThePageComesAfterTheWindowHasGone(): void
    {
        ['answer' => $answer, 'noWindow' => $noWindow] = self::facts();

        self::assertSame(['window gone, 3 rows', '1 row'], $answer['order']);
        self::assertSame(['first' => ['at once'], 'meanwhile' => ['at once'], 'end' => ['at once', 'late']], $noWindow);
    }

    public function testTheKeyboardMovesNothingBehindTheWindowAndWaitsForATap(): void
    {
        ['header' => $header, 'list' => $list] = self::facts();

        self::assertSame([true, true], $header['withKeyboard']);
        self::assertFalse($header['closed']);
        self::assertFalse($header['lowBefore'], 'a phone on its side: the header scrolls away as before');
        self::assertSame(['options', 'open'], $list['atOnce'], 'the list without the focus');
        self::assertSame(['options', 'open', 'focus'], $list['typing'], 'the first tap is for typing');
        self::assertSame(1, $list['closing'], 'and does not reach the select, which would close its list; the next one does');
        self::assertSame(['focus'], $list['mouse'], 'with a mouse the list opens with the focus');
        self::assertSame(['mouse' => 'field', 'finger' => 'title'], self::facts()['quick'], 'and an answer quicker than the window does not close it again');
    }

    public function testASentenceAboutTheWholeFormIsSeenAndHeard(): void
    {
        $refused = self::facts()['refused'];

        self::assertSame(['For members only', 0, 0], $refused['form'], 'the window at its top, the focus on the sentence');
        self::assertSame(['Rated already', 0, 0], $refused['place'], 'so is what took the place of the form');
        self::assertSame(['For members only', 0, 0], $refused['both']);
        self::assertSame('the window', $refused['hidden'][0], 'one that waits for a script says nothing');
        self::assertSame('the window', $refused['field'][0], 'a field that is wrong: the end of the form leads there');
        self::assertSame([300, 200], [$refused['field'][1], $refused['field'][2]], 'and the form stays there');
        self::assertSame('the window', $refused['online'][0], 'the pages of online events as before');
    }

    public function testTheWindowSaysHowManyWithTheTap(): void
    {
        self::assertSame(['before' => '', 'one' => 'Move 1 puzzle', 'two' => 'Move 2 puzzles'], self::facts()['words']);
    }

    public function testAnAnswerThatTakesLongCanBeAskedForAgain(): void
    {
        $slow = self::facts()['slow'];

        self::assertSame(['Move'], $slow['first']);
        self::assertSame(['Longer', 'Again'], $slow['late']);
        self::assertSame(['Move'], $slow['again'], 'from the start');
        self::assertSame(['Move 3 puzzles'], $slow['there']);
        self::assertTrue($slow['failed'], 'without a connection the window says so');
        self::assertSame(['Move'], $slow['afterwards']);
        self::assertSame(['ticked', 'ticked offline'], $slow['sent'], 'the bar\'s form, with the button that was tapped');
    }

    /**
     * All scenarios in one run of the script
     *
     * @return Facts
     */
    private static function facts(): array
    {
        if (self::$facts !== null) {
            return self::$facts;
        }

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/window-stands-still-harness.mjs']);
        $process->setInput('["window","others","closedBefore","answer","noWindow","header","list","slow","words","quick","refused"]');
        $process->setTimeout(60);
        $process->mustRun();

        /** @var Facts $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return self::$facts = $facts;
    }
}
