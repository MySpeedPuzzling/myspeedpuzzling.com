<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The league grid in the browser (assets/league_grid.js, live_swap_choices.js; tests/league-grid-harness.mjs): opens at the
 * latest counted week once its tab is visible, and a live swap keeps the tab, the unfolded team (by its name - rows change
 * places) and the scroll; the browser's own marks never make an unchanged table look changed ("Updated at", a swap). "Jump to my row" opens the tab that has the row.
 */
final class LeagueGridScriptTest extends TestCase
{
    public function testTheGridOpensAtTheLatestWeekAndALiveSwapKeepsWhatTheVisitorDid(): void
    {
        $node = (new ExecutableFinder())->find('node');

        if ($node === null || !is_dir(dirname(__DIR__) . '/node_modules/jsdom')) {
            self::markTestSkipped('node and jsdom are needed to run the script.');
        }

        $process = new Process([$node, __DIR__ . '/league-grid-harness.mjs']);
        $process->mustRun();

        self::assertSame([
            'closed' => [0, 'lg-grid-wrap mb-2'],
            // Week 7 ends at 700 + 160 pinned - 600 wide
            'opened' => [260, 'lg-grid-wrap mb-2 is-under-start is-under-end'],
            'atTheEnd' => 'lg-grid-wrap mb-2 is-under-start',
            'sameIsNoChange' => true,
            'newIsAChange' => true,
            'afterTheSwap' => ['unfolded' => ['Ben'], 'how' => false, 'tab' => 't-2', 'scroll' => [400, 120]],
            'letGo' => true,
            'jump' => ['tab' => 1, 'scrolled' => [['mine', 'center']]],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
