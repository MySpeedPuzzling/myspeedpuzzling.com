<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Opening and closing a window or a list moves the focus for everybody and draws its ring only for who uses the keyboard
 * (DESIGN.md "The Focus Rule", assets/give_focus.js) - tests/give-focus-harness.mjs. A line or a heading that only a script can
 * give the focus to never draws one (components/_buttons.scss) - tests/focus-no-control-harness.mjs. Every scenario must report "ok".
 */
final class GiveFocusScriptTest extends TestCase
{
    #[TestWith(['give-focus-harness.mjs', 5])]
    #[TestWith(['focus-no-control-harness.mjs', 4])]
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
