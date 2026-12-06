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

    public function testTheWebNeverMarksTheGrid(): void
    {
        $web = $this->harness(['app' => false, 'thenLoad' => true]);

        /** @var array{hold: null|string} $afterLoad */
        $afterLoad = $web['afterLoad'];
        self::assertNull($afterLoad['hold']);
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
