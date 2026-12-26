<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Fastest 00:25:00" and "Median 00:55:00" in the result window's chart: no line runs through the words - not the times' own
 * curve, not the other reference line. The real Chart.js with assets/chart_reference_captions.js in jsdom
 * (tests/chart-reference-captions-harness.mjs), one node process for the class.
 */
final class ChartReferenceCaptionsScriptTest extends TestCase
{
    /** @var array<string, array<string, array{through: list<string>, side: string, away: int, left: int}>>|null */
    private static null|array $charts = null;

    public function testWithRoomBothStandAboveTheirLineAtTheLeft(): void
    {
        $chart = self::charts()['clear'];

        foreach (['Fastest', 'Median'] as $caption) {
            self::assertSame(['through' => [], 'side' => 'above', 'away' => 2, 'left' => 4], $chart[$caption]);
        }
    }

    #[DataProvider('provideCharts')]
    public function testNothingRunsThroughTheWords(string $chart): void
    {
        $captions = self::charts()[$chart];

        self::assertSame([], $captions['Fastest']['through']);
        self::assertSame([], $captions['Median']['through']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideCharts(): iterable
    {
        yield 'the times dip under the median, the fastest line close below it' => ['dip'];
        yield 'waves through the median, no gap as wide as the words' => ['waves'];
        yield 'small waves right along the median' => ['aroundTheMedian'];
        yield 'median and fastest a few seconds apart' => ['linesClose'];
        yield 'median and fastest the same' => ['oneLine'];
    }

    public function testTwoLinesNearlyOnOneSpotHaveTheirCaptionsSideBySide(): void
    {
        $captions = self::charts()['linesClose'];

        self::assertSame($captions['Median']['side'], $captions['Fastest']['side']);
        self::assertLessThan(10, $captions['Median']['away']);
        self::assertLessThan(10, $captions['Fastest']['away']);
        self::assertNotSame($captions['Median']['left'], $captions['Fastest']['left']);
    }

    /**
     * @return array<string, array<string, array{through: list<string>, side: string, away: int, left: int}>>
     */
    private static function charts(): array
    {
        if (self::$charts !== null) {
            return self::$charts;
        }

        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/chart-reference-captions-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, array<string, array{through: list<string>, side: string, away: int, left: int}>> $charts */
        $charts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return self::$charts = $charts;
    }
}
