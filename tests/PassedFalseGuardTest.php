<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Twig's `default` filter takes over for everything empty, a passed `false` too: `link: false` handed to a part that asks
 * `link|default(true)` is still a link. A setting that is on unless somebody says no asks `link ?? true`.
 */
final class PassedFalseGuardTest extends TestCase
{
    /** @var array<string, string> template => why it still asks this way. Never add a line, take the fixed ones out */
    private const array NOT_YET = [
        '_solving_time_form.html.twig' => 'question 57, waits for Jan',
        'puzzle_add.html.twig' => 'question 57, waits for Jan',
        'online_stage/_call_bar.html.twig' => 'the stage\'s own part, nobody passes `camera` today',
    ];

    public function testNoTemplateTurnsAPassedFalseIntoTrue(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.twig')->sortByName() as $file) {
            $template = (string) preg_replace('~\{#.*?#\}~s', '', $file->getContents());

            if (preg_match('~\|\s*default\(\s*true\s*\)~', $template) === 1) {
                $found[] = $file->getRelativePathname();
            }
        }

        self::assertEqualsCanonicalizing(array_keys(self::NOT_YET), $found, 'Write `name ?? true` instead of `name|default(true)`; a template that no longer asks this way leaves the list');
    }
}
