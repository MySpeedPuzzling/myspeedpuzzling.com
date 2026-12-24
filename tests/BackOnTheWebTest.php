<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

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

    /**
     * back_in_place.js: no slide while Turbo puts the page back, every other scroll glides as before
     */
    public function testBackDoesNotSlideToItsPlace(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, '--input-type=module', '-e', <<<'JS'
            import { installBackInPlace } from './assets/back_in_place.js';
            const doc = Object.assign(new EventTarget(), { documentElement: { style: {} } });
            installBackInPlace(doc);
            const seen = [];
            for (const action of ['advance', 'restore', 'replace', 'restore']) {
                doc.dispatchEvent(Object.assign(new Event('turbo:visit'), { detail: { action } }));
                seen.push(`${action}:${doc.documentElement.style.scrollBehavior}`);
            }
            doc.dispatchEvent(new Event('turbo:load'));
            seen.push(`load:${doc.documentElement.style.scrollBehavior}`);
            process.stdout.write(seen.join(' '));
            JS], __DIR__ . '/..');

        self::assertSame('advance: restore:auto replace: restore:auto load:', $process->mustRun()->getOutput());
    }
}
