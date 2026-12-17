<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Position your photo" on Edit profile (docs/features/settings.md "The photo") run under node by
 * tests/profile-photo-harness.mjs: the photo always fills the round frame, its own Save sends what the frame shows, the
 * profile's form never hears of it, a photo the browser can not read is sent whole.
 */
final class ProfilePhotoScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/profile-photo-harness.mjs']);
        $process->mustRun();

        /** @var array{scenarios: array<string, string>} $output */
        $output = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(9, count($output['scenarios']));

        foreach ($output['scenarios'] as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
