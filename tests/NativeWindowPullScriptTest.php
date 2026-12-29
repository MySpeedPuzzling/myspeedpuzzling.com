<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * In the iPhone app a finger that moves down on a window's head or on the dimmed page around it stays in the page: else it
 * pulls away the app's own sheet under the window, with a half-filled sign-up in it. What scrolls keeps scrolling
 * (assets/native_window_pull.js in jsdom, tests/native-window-pull-harness.mjs).
 */
final class NativeWindowPullScriptTest extends TestCase
{
    private const string WINDOW = '<div class="modal" id="window" style="overflow-y: auto" data-sh="800" data-ch="800"><div class="modal-content">'
        . '<div class="modal-header" id="head"><h2 id="title">Terms</h2><button type="button" id="close"></button></div>'
        . '<div class="modal-body" id="text" style="overflow-y: auto" data-sh="%d" data-ch="600"><p id="words">Words</p>'
        . '<div id="strip" style="overflow-x: auto" data-sw="900" data-cw="350"><span id="chip">1000</span></div><input id="field"></div></div></div><p id="page">Page</p>';

    private const array DOWN = [[0, 1], [1, 12], [2, 90]];

    public function testAFingerStaysInThePageWhereNothingScrolls(): void
    {
        $long = sprintf(self::WINDOW, 4000);
        $short = sprintf(self::WINDOW, 300);

        [$head, $title, $dimmed, $shortText, $strip, $up] = $this->facts([
            ['html' => $long, 'touch' => '#head', 'moves' => self::DOWN],
            ['html' => $long, 'touch' => '#title', 'moves' => self::DOWN],
            ['html' => $long, 'touch' => '#window', 'moves' => self::DOWN],
            ['html' => $short, 'touch' => '#words', 'moves' => self::DOWN],
            ['html' => $short, 'touch' => '#chip', 'moves' => self::DOWN],
            // Up and then down in one go
            ['html' => $long, 'touch' => '#head', 'moves' => [[0, -4], [0, 60]]],
        ]);

        // From the first move on: later the phone has given the finger to its sheet
        foreach (['head' => $head, 'title' => $title, 'dimmed page' => $dimmed, 'short text' => $shortText, 'down on a strip' => $strip] as $where => $facts) {
            self::assertSame([true, true, true], $facts['moves'], $where);
            // The browser still makes its click of a finger that did not move
            self::assertFalse($facts['landing'], $where);
            // A pull is no tap
            self::assertSame([], $facts['clicked'], $where);
        }

        self::assertSame([true, true], $up['moves']);
    }

    public function testWhatScrollsOrBelongsToSomethingElseIsLeftAlone(): void
    {
        $long = sprintf(self::WINDOW, 4000);
        $short = sprintf(self::WINDOW, 300);
        // A window without a scrolling text of its own scrolls as a whole
        $tall = str_replace('data-sh="800"', 'data-sh="1500"', $short);

        $facts = $this->facts([
            ['html' => $long, 'touch' => '#words', 'moves' => self::DOWN],
            ['html' => $tall, 'touch' => '#head', 'moves' => self::DOWN],
            ['html' => $short, 'touch' => '#chip', 'moves' => [[-6, 1], [-40, 20], [-40, 80]]],
            ['html' => $short, 'touch' => '#field', 'moves' => self::DOWN],
            ['html' => $long, 'touch' => '#head', 'moves' => self::DOWN, 'fingers' => 2],
            ['html' => $long, 'touch' => '#page', 'moves' => self::DOWN],
            // The online events' own pages
            ['html' => $long, 'touch' => '#head', 'moves' => self::DOWN, 'body' => 'links-as-before'],
        ]);

        foreach ($facts as $case => $fact) {
            self::assertSame([false, false, false], $fact['moves'], 'Case ' . $case);
            self::assertFalse($fact['lifting'], 'Case ' . $case);
            self::assertSame([], $fact['clicked'], 'Case ' . $case);
        }
    }

    public function testTheSwipeBackFromTheLeftEdgeReachesTheApp(): void
    {
        $long = sprintf(self::WINDOW, 4000);
        $back = [[7, 1], [40, 3], [250, 9]];

        [$head, $dimmed, $middle, $down] = $this->facts([
            ['html' => $long, 'touch' => '#head', 'moves' => $back, 'from' => 5],
            ['html' => $long, 'touch' => '#window', 'moves' => $back, 'from' => 5],
            ['html' => $long, 'touch' => '#head', 'moves' => $back],
            ['html' => $long, 'touch' => '#head', 'moves' => self::DOWN, 'from' => 5],
        ]);

        self::assertSame([false, false, false], $head['moves'], 'It closes the window: held, it stayed open');
        self::assertSame([false, false, false], $dimmed['moves']);
        self::assertSame([], $head['clicked']);
        self::assertSame([true, true, true], $middle['moves'], 'Not from the edge');
        self::assertSame([true, true, true], $down['moves'], 'A pull from the edge still never takes the sheet of the app');
    }

    public function testAFingerThatSlipsALittleStillTapsOnceAndOnlyWhatItBeganOn(): void
    {
        $long = sprintf(self::WINDOW, 4000);
        $slip = [[0, 3], [1, 8]];

        [$slipped, $still, $outside, $far, $andBack] = $this->facts([
            ['html' => $long, 'touch' => '#close', 'moves' => $slip],
            ['html' => $long, 'touch' => '#close', 'moves' => []],
            ['html' => $long, 'touch' => '#close', 'moves' => $slip, 'endsOn' => '#head'],
            ['html' => $long, 'touch' => '#close', 'moves' => self::DOWN],
            ['html' => $long, 'touch' => '#close', 'moves' => [[0, 60], [0, 2]]],
        ]);

        // The browser's own click is prevented, so ours is the only one
        self::assertTrue($slipped['lifting']);
        self::assertSame(['close'], $slipped['clicked']);

        // Nothing moved (a screen reader's press is one of these): the browser clicks, we do not
        self::assertFalse($still['lifting']);
        self::assertSame([], $still['clicked']);

        foreach (['lifted beside it' => $outside, 'a pull from it' => $far, 'a pull and back' => $andBack] as $case => $facts) {
            self::assertSame([], $facts['clicked'], $case);
        }
    }

    /**
     * @param list<array<string, mixed>> $scenarios
     *
     * @return list<array{landing: bool, moves: list<bool>, lifting: bool, clicked: list<string>}>
     */
    private function facts(array $scenarios): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-window-pull-harness.mjs']);
        $process->setInput(json_encode($scenarios, JSON_THROW_ON_ERROR));
        $process->setTimeout(90);
        $process->mustRun();

        /** @var list<array{landing: bool, moves: list<bool>, lifting: bool, clicked: list<string>}> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($scenarios), $facts);

        return $facts;
    }
}
