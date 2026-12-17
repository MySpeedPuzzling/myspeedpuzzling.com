<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The scripts of the settings pages (docs/features/settings.md) run under node by tests/settings-pages-harness.mjs: a
 * private profile asks before anything is saved, "Saved" and "Couldn't save" stand in the row they are about, Edit
 * profile knows what is not saved yet and asks before it is lost, old addresses lead to the new places.
 */
final class SettingsPagesScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/settings-pages-harness.mjs']);
        $process->mustRun();

        /** @var array{scenarios: array<string, string>} $output */
        $output = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(16, count($output['scenarios']));

        foreach ($output['scenarios'] as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
