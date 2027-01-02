<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Who is solving with you?" of a stopwatch: what is ticked and what is offered while typing. The real controller in jsdom
 * (tests/stopwatch-people-harness.mjs), one run for everything
 */
final class StopwatchPeopleScriptTest extends TestCase
{
    public function testTickingAndSearching(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/stopwatch-people-harness.mjs']);
        $process->mustRun();

        /** @var array<string, array<string, mixed>> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        // [ticked, is "Add" still off]
        self::assertSame([
            'start' => [[], true],
            'taken' => [['#EVA,Tom', '#EVA', 'Tom'], false],
            'other' => ['#EVA,Tom', '#EVA,#JAN', '#EVA', 'Tom', '#JAN'],
            'without' => ['#EVA,#JAN', '#EVA', '#JAN'],
            'given' => [[], true],
        ], $facts['team'], 'A team is ticked as long as everybody in it is');

        self::assertSame(['own' => [true, 'Add'], 'each' => [false, 'Show the code'], 'chosen' => [false, 'Add'], 'guest' => ['in the result', 'you stop']], $facts['kind']);
        self::assertSame([
            'account' => [false, 'Add and invite'],
            'guestOnly' => [false, 'Show the code'],
            'late' => [[true, 'Add'], [false, 'Add'], [false, 'Add and invite']],
        ], $facts['invite']);

        // [is it off, its words, its name, is "Add without a message" hidden]
        self::assertSame([
            'nobody' => [true, 'Add', '', true],
            'guest' => [false, 'Add', '', true],
            'account' => [false, 'Add and invite', 'invite', false],
            'guestAgain' => [false, 'Add', '', true],
        ], $facts['sameClock']);

        // [what cannot be ticked, is "That is the maximum" still hidden]
        self::assertSame([
            'start' => ['A,B,C'],
            'full' => [['A,B', 'A', 'B'], ['A,B,C', 'C'], false],
            'again' => [['A,B,C'], true],
        ], $facts['room'], 'Room for two');

        self::assertSame(['start' => 4, 'searched' => ['C,D'], 'all' => [6, true, 'B,D']], $facts['teams']);

        self::assertSame([
            'seen' => ['Žofie'],
            // Neither who is there already nor the player
            'offered' => ['<b>Zoe</b>#ZOE', '#K7PLM2', 'zoas a guest'],
            'added' => [['#ZOE'], '&lt;b&gt;Zoe&lt;/b&gt;', '', '#ZOE'],
            'known' => [],
            'code' => [],
            'hidden' => false,
            'several' => ['Aunt Zoeas a guest', 'Benas a guest'],
            'guest' => [['Aunt Zoe', '#K7PLM2', '#ZOE'], 'Aunt Zoein the result'],
            'offline' => ['#ABCas a guest'],
        ], $facts['search']);

        self::assertSame([
            'chosen' => true,
            'written' => [false, 'Aunt Zoe is not added'],
            'filtered' => [true, true],
        ], $facts['send'], 'A name written and not added is not lost without a word');

        // A press of the button: [was it stopped, is the red sentence there, is the field still written in]
        self::assertSame([
            'buttonsAside' => [true, false, false],
            'enter' => [false, false, false],
            'pressedLater' => [true, true, true],
            'pressedWhileWriting' => [true, true, true],
            'focusMovedToButton' => true,
            // [a tap on a row keeps the keyboard until it is done, one beside it does not]
            'row' => [true, false],
            'chosen' => [['Aunt Zoe'], false],
        ], $facts['phone'], 'On a phone the red sentence comes for a press of the button, not for a keyboard that goes');
    }
}
