<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The way back stands at the same edge as the page's title (_back_button.html.twig): where the page is a column in the
 * middle, it is the first thing in that column - never above it, at the edge of the window.
 */
final class WayBackEdgeGuardTest extends TestCase
{
    private const string WAY_BACK = '(?:_return_back_button|_page_crumbs|_back_button)\.html\.twig\'';
    private const string COLUMN = '<div class="(?:mx-auto"|row justify-content-center")';

    public function testTheWayBackIsInTheColumnOfTheTitle(): void
    {
        $seen = 0;
        $above = [];

        foreach ((new Finder())->files()->in(__DIR__ . '/../templates')->name('*.twig') as $file) {
            $content = $file->getContents();
            $seen += preg_match('~' . self::WAY_BACK . '~', $content);

            // The whole statement, over several lines too, and nothing but space between it and the column
            if (preg_match('~' . self::WAY_BACK . '(?:(?!\}\}\s*\n|%\}\s*\n).)*(?:\}\}|%\})\s*\n\s*' . self::COLUMN . '~s', $content) === 1) {
                $above[] = $file->getRelativePathname();
            }
        }

        self::assertGreaterThan(100, $seen, 'The way back has other names now: this test looks for nothing.');
        self::assertSame([], $above, 'Move the way back into the column, before the title.');
    }
}
