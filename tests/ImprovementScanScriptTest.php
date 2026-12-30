<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Scan it" where a puzzle misses its barcode (assets/controllers/improvement_scan_controller.js): the page moves while the
 * scanner's window still covers it - tests/improvement-scan-harness.mjs. "Is it the same puzzle?" (same_puzzle_controller.js)
 * comes into sight and takes the focus once that window has gone, whenever the answer comes - tests/same-puzzle-harness.mjs,
 * with the real Bootstrap. Every scenario must report "ok".
 */
final class ImprovementScanScriptTest extends TestCase
{
    #[TestWith(['improvement-scan-harness.mjs', 3])]
    #[TestWith(['same-puzzle-harness.mjs', 5])]
    public function testEveryScenarioOfTheHarnessPasses(string $harness, int $scenarios): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/' . $harness]);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount($scenarios, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
