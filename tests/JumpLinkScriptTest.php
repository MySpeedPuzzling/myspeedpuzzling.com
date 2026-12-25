<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A link to a place on the same page glides there without asking the server for the page again, and Back still leaves the
 * page (assets/controllers/jump_link_controller.js `glide`). Runs the real controller under node.
 */
final class JumpLinkScriptTest extends TestCase
{
    public function testTheTapStaysOnThePage(): void
    {
        $process = new Process(['node', __DIR__ . '/jump-link-harness.mjs']);
        $process->mustRun();

        // Taken from Turbo, the address, new history entries, what Turbo's history was told, scrolled without the glide
        self::assertSame([
            'own' => [true, '#place', 0, '#place kept', null],
            'held' => [true, '#other', 0, '#other kept', null],
            // Not loaded yet, another page, a new tab: not ours
            'missing' => [false, '#other', 0, null, null],
            'away' => [false, '#other', 0, null, null],
            'newTab' => [false, '#other', 0, null, null],
            // Past parts that load as they come into view
            'instant' => [true, '#place', 0, '#place kept', 'place auto'],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
