<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The dots on a button that opens more are ⋮ in the Android app, ⋯ everywhere else (DESIGN.md "The List Rule"). One template
 * and one script decide it, no page does.
 */
final class MoreIconGuardTest extends TestCase
{
    /** @var array<string, string> file => why it writes the icon itself */
    private const array OWN = [
        'assets/more_icon.js' => 'the one for scripts',
        'templates/_more_icon.html.twig' => 'the one for templates',
        'assets/controllers/results_desk_controller.js' => 'a page of live events: after 28 February 2027 (docs/TODO.md)',
    ];

    public function testNoPageWritesTheDotsItself(): void
    {
        $found = [];
        $root = dirname(__DIR__);

        foreach (new Finder()->files()->in([$root . '/templates', $root . '/assets'])->name(['*.html.twig', '*.js'])->sortByName() as $file) {
            if (str_contains($file->getContents(), 'bi-three-dots')) {
                $found[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        self::assertSame(
            [],
            array_values(array_diff($found, array_keys(self::OWN))),
            "Use include('_more_icon.html.twig', with_context = false), in a script moreIcon() of assets/more_icon.js.",
        );
        self::assertSame([], array_values(array_diff(array_keys(self::OWN), $found)), 'Not there any more: take it off OWN.');
    }
}
