<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Back and Forward belong to Turbo, on the web too: the page is fetched fresh and shown where it was scrolled. From
 * February to December 2026 app.js answered each with a full page load - every Back started at the top of the page.
 */
final class BackOnTheWebTest extends TestCase
{
    public function testNoScriptTakesBackAwayFromTurbo(): void
    {
        $taking = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../assets')->name('*.js') as $file) {
            // A listener for the start of a visit that stops it: only `turbo:before-visit` (a link) may be asked about
            if (preg_match('/[\'"]turbo:visit[\'"],(?:(?!addEventListener).){0,400}?preventDefault\(/s', $file->getContents()) === 1) {
                $taking[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $taking, 'Back then loads the page in full and lands at the top (.claude/rules/frontend.md "Turbo Configuration")');
    }
}
