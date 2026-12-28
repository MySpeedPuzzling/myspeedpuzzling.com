<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A point right on the end of a chart's axis is drawn whole (comparison_chart_controller.js) - tests/chart-edge-harness.mjs
 */
final class ChartEdgeScriptTest extends TestCase
{
    public function testAPointOnTheEndOfAnAxisIsNotCut(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/chart-edge-harness.mjs']);
        $process->mustRun();

        // Chart.js alone would cut it: without that the test would prove nothing
        self::assertSame(['without' => true, 'with' => false, 'noRoom' => true], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
