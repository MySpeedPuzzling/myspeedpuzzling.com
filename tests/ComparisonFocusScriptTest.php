<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Somebody leaves the comparison, or comes back with Undo (docs/features/undo.md): the focus never falls to the top of the page.
 */
final class ComparisonFocusScriptTest extends TestCase
{
    public function testTheFocusStaysInTheLineUp(): void
    {
        $process = new Process([new ExecutableFinder()->find('node') ?? 'node', __DIR__ . '/comparison-focus-harness.mjs']);
        $process->mustRun();

        self::assertSame([
            'next' => 'cleo',
            'before' => 'anna',
            'nobodyLeft' => 'add',
            'back' => 'anna',
            'untouched' => 'nowhere',
            'elsewhere' => 'undo',
            'listening' => 0,
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
