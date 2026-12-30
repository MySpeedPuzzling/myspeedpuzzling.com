<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A link to a place on the same page glides there without asking the server for the page again, and Back still leaves the
 * page (assets/controllers/jump_link_controller.js `glide`); a jump to words in a closed fold opens it (`jump`). Runs the real controller under node.
 */
final class JumpLinkScriptTest extends TestCase
{
    public function testTheTapStaysOnThePage(): void
    {
        $process = new Process(['node', __DIR__ . '/jump-link-harness.mjs']);
        $process->mustRun();

        // Taken from Turbo, the address, new history entries, what Turbo's history was told
        self::assertSame([
            'own' => [true, '#place', 0, '#place kept'],
            'held' => [true, '#other', 0, '#other kept'],
            // Not loaded yet, another page, a new tab: not ours
            'missing' => [false, '#other', 0, null],
            'away' => [false, '#other', 0, null],
            'newTab' => [false, '#other', 0, null],
            'folds' => [true, true, '#words'],
            'top' => [true, 'HTML'],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
