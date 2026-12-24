<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A part of a page that did not load says so at once, once aloud, and "Try again" brings its shapes back and asks anew -
 * a frame, a box a script fills and a deferred Live component (tests/loading-place-harness.mjs, the real Stimulus).
 */
final class LoadingPlaceScriptTest extends TestCase
{
    public function testAFailedLoadCanBeTriedAgain(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/loading-place-harness.mjs']);
        $process->mustRun();

        $words = 'This did not load. Try again';

        self::assertSame([
            'prevented' => true,
            // A filled frame is no waiting place: Turbo says it its own way
            'filledPrevented' => false,
            'failed' => ['frame' => 'One ' . $words . ' Two ' . $words, 'alerts' => 1, 'filled' => 'Content', 'script' => $words, 'live' => $words, 'busy' => 0],
            'again' => [
                'frame' => 'One shapes Two shapes',
                'script' => 'shapes',
                'live' => 'shapes',
                // The frame's address is gone first and back a task later: the cancelled request takes `busy` away as it ends,
                // and without `busy` the second wait never says "This takes longer than usual"
                'asked' => ['script', null, '/part'],
                'renders' => 1,
                'busy' => 2,
                'focus' => 'place',
            ],
            // Right before the content comes the shapes go (the library would keep them beside it), the focus does not
            'rendered' => ['words' => '', 'focus' => 'live'],
            // Never src="null": the script that took the address away is asked instead
            'taken' => [[$words, null], ['shapes', null], ['shapes', null], 1],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
