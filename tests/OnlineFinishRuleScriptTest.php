<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The finish rule's twin on the page (assets/online/compete_flow.js finishOf(), mergeFinishTaps(), pageFinish()) run
 * under node by tests/online-finish-rule-harness.mjs against the cases src/Value/OnlineFinishRule.php is pinned against
 * (tests/fixtures/online-finish-cases.json, docs/features/online-competitions/venue.md §4). Every scenario must report
 * "ok".
 */
final class OnlineFinishRuleScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-finish-rule-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(25, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
