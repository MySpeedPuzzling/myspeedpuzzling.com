<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The site search in the browser (docs/features/site-search.md), run under node by tests/site-search-harness.mjs: the
 * rules of assets/site_search.js and the web overlay + panel controllers in jsdom with the real Stimulus - the field
 * focused in the same tap, `/` and Ctrl/⌘+K, Esc, the focus trap, the arrow keys (aria-activedescendant), one request
 * per pause in typing, recent searches as text only under the player's own key, and the native field's fill events.
 */
final class SiteSearchScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/site-search-harness.mjs']);
        $process->mustRun();

        /** @var array{scenarios: array<string, string>} $output */
        $output = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(19, count($output['scenarios']));

        foreach ($output['scenarios'] as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
