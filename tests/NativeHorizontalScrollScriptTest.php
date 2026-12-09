<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * In the Android app a sideways swipe on a strip (Trending, At events this week, Your events, chips) is not taken by
 * Hotwire's pull-to-refresh at the top of a page: the touch marks the horizontal scroller it started in before Hotwire's
 * own listener looks for the mark (assets/native_horizontal_scroll.js in jsdom, tests/native-horizontal-scroll-harness.mjs).
 */
final class NativeHorizontalScrollScriptTest extends TestCase
{
    private const string STRIP = '<section id="page"><div id="strip" style="overflow-x: auto" data-sw="1200" data-cw="390"><a id="card" href="/en/puzzle/1"><img id="cover" alt=""></a></div></section>';

    public function testATouchOnAStripMarksTheStripBeforeHotwireLooks(): void
    {
        $facts = $this->scenario(self::STRIP, '#cover');

        self::assertSame(['strip'], $facts['marked']);
        self::assertTrue($facts['hotwireSaw']);
        self::assertNull($facts['error']);
    }

    public function testATouchOutsideAStripKeepsThePull(): void
    {
        $facts = $this->scenario(self::STRIP . '<p id="text">Popular</p>', '#text');

        self::assertSame([], $facts['marked']);
        self::assertFalse($facts['hotwireSaw']);
    }

    public function testAStripThatFitsOrDoesNotScrollIsLeftAlone(): void
    {
        // Everything fits: nothing to swipe
        $fits = $this->scenario('<div id="strip" style="overflow-x: auto" data-sw="390" data-cw="390"><a id="card">x</a></div>', '#card');
        self::assertSame([], $fits['marked']);

        // Wider content that is clipped, not scrolled
        $hidden = $this->scenario('<div id="strip" style="overflow-x: hidden" data-sw="1200" data-cw="390"><a id="card">x</a></div>', '#card');
        self::assertSame([], $hidden['marked']);
    }

    public function testTheNearestScrollerAndNeverTheBody(): void
    {
        $nested = $this->scenario('<div id="outer" style="overflow-x: scroll" data-sw="2000" data-cw="390"><div id="inner" style="overflow-x: auto" data-sw="900" data-cw="300"><span id="chip">x</span></div></div>', '#chip');
        self::assertSame(['inner'], $nested['marked']);

        $body = $this->scenario('<p id="text">x</p>', '#text', pageOverflows: true);
        self::assertSame([], $body['marked']);
    }

    /**
     * @return array{marked: list<string>, hotwireSaw: null|bool, error: null|string}
     */
    private function scenario(string $html, string $touch, bool $pageOverflows = false): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-horizontal-scroll-harness.mjs']);
        $process->setInput(json_encode([['html' => $html, 'touch' => $touch, 'pageOverflows' => $pageOverflows]], JSON_THROW_ON_ERROR));
        $process->setTimeout(90);
        $process->mustRun();

        /** @var list<array{marked: list<string>, hotwireSaw: null|bool, error: null|string}> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(1, $results);

        return $results[0];
    }
}
