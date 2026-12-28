<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The words of a chart are in the letters of the page (assets/chart_letters.js), also when the chart was made before the
 * letters arrived. Runs the real Chart.js in jsdom (tests/chart-letters-harness.mjs).
 */
final class ChartLettersScriptTest extends TestCase
{
    public function testAChartTakesTheLettersOfThePage(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/chart-letters-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array{own: string, withoutSheet: bool, before: array<string, string>, after: array<string, string>, ready: array<string, string>} $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $page = ['axis' => 'Rubik, sans-serif', 'tooltip' => 'Rubik, sans-serif'];

        self::assertTrue($facts['withoutSheet']);
        self::assertSame($page, $facts['ready'], 'the letters are there');
        self::assertSame(['axis' => $facts['own'], 'tooltip' => $facts['own']], $facts['before'], 'the letters are on their way');
        self::assertSame($page, $facts['after'], 'they have arrived');
    }

    /** A controller that builds a chart without ux-chartjs gets no `chartjs:init`, so it asks for the letters itself */
    public function testEveryPlaceThatMakesChartsAsksForThem(): void
    {
        $assets = __DIR__ . '/../assets';
        self::assertStringContainsString('useLettersOfThePage(event.detail.Chart)', (string) file_get_contents($assets . '/app.js'));

        $own = 0;

        foreach (glob($assets . '/controllers/*.js') ?: [] as $file) {
            $script = (string) file_get_contents($file);

            if (preg_match('/new (this\.)?Chart\(/', $script) === 1) {
                $own++;
                self::assertStringContainsString('useLettersOfThePage(', $script, basename($file));
            }
        }

        self::assertGreaterThan(0, $own);
    }
}
