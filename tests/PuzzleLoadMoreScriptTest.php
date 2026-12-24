<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The puzzle list is a class B page in the apps (docs/features/mobile-apps/native-chrome.md "The puzzle list as B"):
 * puzzle_load_more_controller.js marks the grid with the number of appended pages (`data-msp-refresh-hold`, so the
 * refresh never re-renders PuzzleSearch over them); a copy kept for Back holds its pages and loads nothing again, a page
 * loaded fresh loads the remembered pages as before (tests/puzzle-load-more-harness.mjs, the real Stimulus).
 */
final class PuzzleLoadMoreScriptTest extends TestCase
{
    public function testACopyKeptForBackLoadsNothingAgain(): void
    {
        $copy = $this->harness(['hold' => 2, 'remembered' => 2, 'thenLoad' => true]);

        self::assertSame([], $copy['fetchedAtConnect'], 'its two pages are in the copy');
        self::assertSame(6, $copy['itemsAtConnect']);
        /** @var array{items: int, hold: string, fetched: list<string>, hidden: bool} $afterLoad */
        $afterLoad = $copy['afterLoad'];
        self::assertSame([8, '3', ['/en/puzzle-search-items?page=4']], [$afterLoad['items'], $afterLoad['hold'], $afterLoad['fetched']], 'the next page continues after them');
        self::assertTrue($afterLoad['hidden'], 'the mark takes no room in the grid');
    }

    public function testAFreshPageLoadsTheRememberedPagesAndHoldsThem(): void
    {
        $fresh = $this->harness(['remembered' => 2]);

        self::assertSame(['/en/puzzle-search-items?page=2', '/en/puzzle-search-items?page=3'], $fresh['fetchedAtConnect']);
        self::assertSame('2', $fresh['holdAtConnect']);
        // A child of the grid, never its attribute: the library lays a script's attributes back over its re-renders, but
        // replaces the grid's content - the mark goes with the pages (NativePageRefreshScriptTest, the real library)
        self::assertFalse($fresh['gridAttribute']);
    }

    public function testAFilterChangeLetsTheListBeRefreshedAgain(): void
    {
        $result = $this->harness(['thenLoad' => true, 'thenFilter' => true]);

        /** @var array{hold: null|string} $afterFilter */
        $afterFilter = $result['afterFilter'];
        self::assertNull($afterFilter['hold'], 'page one again: nothing appended to hold');
    }

    /**
     * A copy taken while a page loaded (a disabled button with its spinner) shows the button ready again on Back - and
     * while a page loads the button is `aria-busy`, so such a page is not kept at all (native_page_cache.js)
     */
    public function testACopyTakenMidLoadShowsTheButtonReady(): void
    {
        $result = $this->harness(['hold' => 1, 'midLoad' => true]);
        self::assertSame(['disabled' => false, 'wheel' => false, 'busy' => null], $result['buttonAtConnect']);

        $loading = $this->harness(['busyWhileLoading' => true]);
        self::assertSame(['disabled' => true, 'wheel' => true, 'busy' => 'true'], $loading['whileLoading']);
        self::assertSame(['disabled' => false, 'wheel' => false, 'busy' => null], $loading['afterLoading']);
    }

    /**
     * "Show more" tapped while the list re-renders (the background refresh's quiet render, or the library's own - a filter): it waits for that render (which puts page one
     * back) and then loads page two from page one's button - never a page appended under a render that drops it
     */
    public function testATapDuringABackgroundReRenderWaitsForIt(): void
    {
        foreach (['quiet', 'busy'] as $render) {
            $result = $this->harness([$render => true]);

            self::assertSame([], $result['fetchedWhileQuiet'], $render);
            self::assertSame(['fetched' => ['/en/puzzle-search-items?page=2'], 'items' => 4, 'hold' => '1'], $result['afterQuiet'], $render);
        }
    }

    /**
     * What stands under the list follows it: the next step, how many are shown, "Show all" from where the list is now
     */
    public function testTheEndOfTheListSaysWhatIsLeft(): void
    {
        /** @var array{label: string, count: string, allUrl: string} $afterLoad */
        $afterLoad = $this->harness(['app' => false, 'thenLoad' => true])['afterLoad'];

        self::assertSame(
            ['Show 1 more', '4 of 40', '/en/puzzle-search-items?page=3&all=1'],
            [$afterLoad['label'], $afterLoad['count'], $afterLoad['allUrl']],
        );
    }

    /**
     * "Show all" brings the rest at once and nothing stands under the list any more; Back finds it whole again
     */
    public function testShowAllBringsTheRestAndBackFindsItAgain(): void
    {
        foreach (['the apps' => true, 'the web' => false] as $where => $app) {
            /** @var array{items: int, footer: string, kept: string} $afterLoad */
            $afterLoad = $this->harness(['app' => $app, 'thenAll' => true])['afterLoad'];

            self::assertSame([12, ''], [$afterLoad['items'], $afterLoad['footer']], $where);
            self::assertStringContainsString('"pages":1,"all":true', $afterLoad['kept'], $where);

            $back = $this->harness(['app' => $app, 'remembered' => 2, 'rememberedAll' => true]);
            self::assertSame(['/en/puzzle-search-items?page=2', '/en/puzzle-search-items?page=3&all=1'], $back['fetchedAtConnect'], $where);
        }

        // The switch of back_in_place.js off: the web starts at page one
        self::assertSame([], $this->harness(['app' => false, 'back' => false, 'remembered' => 2])['fetchedAtConnect']);
    }

    public function testTheWebNeverMarksTheGrid(): void
    {
        $web = $this->harness(['app' => false, 'thenLoad' => true]);

        /** @var array{hold: null|string} $afterLoad */
        $afterLoad = $web['afterLoad'];
        self::assertNull($afterLoad['hold']);
    }

    /**
     * A popular window's last page (docs/features/puzzle-overview/popular-puzzles.md): the footer becomes the answer's
     * "Browse all puzzles" instead of going empty
     */
    public function testAPopularWindowsLastPageLeavesBrowseAllInTheFooter(): void
    {
        $result = $this->harness(['app' => false, 'thenLoad' => true, 'lastPage' => true]);

        /** @var array{items: int, footer: string} $afterLoad */
        $afterLoad = $result['afterLoad'];
        self::assertSame(4, $afterLoad['items']);
        self::assertStringContainsString('data-testid="popular-browse-all"', $afterLoad['footer']);
    }

    /**
     * The library keeps a row a script added when the re-rendered page one has one with its id - unmorphed (a puzzle of
     * the popular week's "Show more" page also on All time's page one kept "N puzzlers"). The appended rows are marked
     * and leave right before the re-render; page one's rows stay to be morphed
     */
    public function testTheAppendedRowsLeaveBeforeTheComponentReRenders(): void
    {
        foreach ([true, false] as $app) {
            $result = $this->harness(['app' => $app, 'thenLoad' => true, 'thenRender' => true]);

            /** @var array{items: int, appended: int} $afterLoad */
            $afterLoad = $result['afterLoad'];
            self::assertSame(4, $afterLoad['items']);
            self::assertSame(2, $afterLoad['appended']);
            self::assertSame(['items' => 2, 'appended' => 0], $result['afterRender']);
        }
    }

    /**
     * The read-time guard leaving a puzzle out of an earlier page shifts the next one: a fetched row the grid shows already
     * is skipped (no repeated puzzle, no duplicate id)
     */
    public function testARowTheListShowsAlreadyIsNotAppendedAgain(): void
    {
        $result = $this->harness(['app' => false, 'thenLoad' => true, 'overlap' => true]);

        /** @var array{items: int, appended: int, ids: list<string>} $afterLoad */
        $afterLoad = $result['afterLoad'];
        self::assertSame(['puzzle-list-item-1', 'puzzle-list-item-2', 'puzzle-list-item-3', 'puzzle-list-item-4'], $afterLoad['ids']);
        self::assertSame(2, $afterLoad['appended']);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function harness(array $input): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/puzzle-load-more-harness.mjs']);
        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array<string, mixed> $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $result;
    }
}
