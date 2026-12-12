<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Notification settings' autosave (assets/controllers/settings_autosave_controller.js, docs/features/notifications.md
 * "Settings") run under node by tests/settings-autosave-harness.mjs with the real Stimulus in jsdom: "Saved" only for a
 * confirmed `{"saved": true}` that was not redirected, every failure (redirect, 422, 500, offline) puts the control back
 * and stays on screen until a save succeeds, and the page's sections save one after another.
 */
final class SettingsAutosaveScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/settings-autosave-harness.mjs']);
        $process->mustRun();

        /** @var array{scenarios: array<string, string>} $output */
        $output = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(10, count($output['scenarios']));

        foreach ($output['scenarios'] as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
