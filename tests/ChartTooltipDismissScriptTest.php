<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A chart's tooltip closes when a finger goes down outside the chart: Chart.js hides it only on the canvas' mouseout,
 * which a phone makes up after a plain tap but never for a scroll, so the tapped point's tooltip stayed over the chart
 * while scrolling it into place for a screenshot (Android test 2026-12-14, Insights "Your form over time"). Runs the real Chart.js with assets/chart_tooltip_dismiss.js in jsdom
 * (tests/chart-tooltip-dismiss-harness.mjs), one node process for the class.
 */
final class ChartTooltipDismissScriptTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static null|array $facts = null;

    public function testATapOnTheChartShowsTheTooltipAndKeepsIt(): void
    {
        $facts = self::facts();

        self::assertTrue($facts['shownAfterTap']);
        self::assertSame(1, $facts['activeAfterTap']);
        self::assertTrue($facts['shownAfterSecondTapOnChart']);
    }

    public function testATapOutsideTheChartClosesTheTooltip(): void
    {
        $facts = self::facts();

        self::assertFalse($facts['shownAfterTapOutside']);
        self::assertSame(0, $facts['activeAfterTapOutside']);
        self::assertSame(1, $facts['updatesForOneTapOutside']);
    }

    public function testATapWithNoTooltipShownRedrawsNothing(): void
    {
        $facts = self::facts();

        self::assertSame(0, $facts['updatesForTapWithNothingShown']);
        self::assertSame(0, $facts['instancesAfterDestroy']);
        self::assertTrue($facts['tapAfterDestroyFine']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function facts(): array
    {
        if (self::$facts !== null) {
            return self::$facts;
        }

        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/chart-tooltip-dismiss-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return self::$facts = $facts;
    }
}
