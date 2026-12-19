<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The league grid in the browser (assets/league_grid.js, live_swap_choices.js; tests/league-grid-harness.mjs): opens at the
 * latest counted week once its tab is visible, and a live swap keeps the tab, the unfolded team (by its name - rows change
 * places) and the scroll, also of a closed tab; the browser's own marks never make an unchanged table look changed
 * ("Updated at", a swap). "Jump to my row" opens the tab that has the row and shows it with the table's header. What only a
 * layout shows is held by the rules in the stylesheet.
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
            // Scrolled by the page's own line, the same as the script would, and left there; without room for a pinned
            // "Behind" (84 wide) the latest week stands right before the total
            'beforeThePaint' => [[260, true, true, true], [176, true, true, true]],
            'closedTab' => [[90, 40], [260, 0]],
            'openParts' => ['rows' => [false, true, false], 'folded' => false, 'unplaced' => false, 'how' => [true, false]],
            'openBlock' => [true, false],
            'tabThereAndBack' => [true, 't-1'],
            'jump' => ['tab' => 1, 'scrolled' => [['mine', 'center']]],
            'jumpToAFoldedRow' => ['open' => true, 'tab' => 0, 'scrolled' => [['folded', 'center']]],
            'jumpInAGrid' => [
                'box' => [['inside', 445], ['box', 'start']],
                'near' => [['box', 'start']],
                'far' => [['mine', 'center']],
            ],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * What a browser showed and nothing here can measure (headless Chrome, 2026-12-19) - each rule with what it prevents.
     */
    public function testTheStylesKeepWhatTheBrowserCheckFound(): void
    {
        $league = (string) file_get_contents(dirname(__DIR__) . '/assets/styles/_league.scss');
        $organizer = (string) file_get_contents(dirname(__DIR__) . '/assets/styles/_organizer.scss');

        foreach (
            [
            'the hidden texts of the cells make the page longer (up to 1,760 px under the footer)' => [$league, '/\.lg-grid-wrap\.custom-table-wrapper \{[^}]*position: relative;/'],
            'the same in the organiser\'s overview' => [$organizer, '/\.mng-table-scroll \{[^}]*position: relative;/'],
            'a finger finds nothing but the box to scroll' => [$league, '/@media \(pointer: coarse\) \{\s*max-height: 60vh;/'],
            'the box is five rows high on a phone held sideways' => [$league, '/@media \(max-height: 479\.98px\) \{\s*max-height: none;/'],
            'pairs and teams have 60 px for the weeks at 600 px' => [$league, '/@media \(max-width: 991\.98px\) \{\s*\.lg-grid-wrap--people/'],
            'the chips run out of a phone\'s page instead of scrolling' => [$league, '/\.lg-status \{[^}]*flex-wrap: nowrap;/'],
            'the points table of the dark embed is dark on dark' => [$league, '/\.standing-embed--dark \{.*\.lg-points \{\s*color: #e9ecf2;/s'],
            'the whole name is nowhere on a phone' => [$league, '/\[open\] > \.lg-row-line \.lg-name \{[^}]*-webkit-line-clamp: unset;/'],
            ] as $without => [$styles, $rule]
        ) {
            self::assertMatchesRegularExpression($rule, $styles, 'Without it ' . $without);
        }
    }
}
