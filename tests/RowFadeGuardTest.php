<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The end of a row that slides fades by a mask (the mixin `fades-where-it-goes-on`, scroll_tabs_controller.js), never by the colour of a
 * card or the page painted over it: on another ground, or in dark, that is a grey patch, and it stands there also when nothing slides
 */
final class RowFadeGuardTest extends TestCase
{
    /** Painted over a picture, under words */
    private const array OVER_PICTURES = ['_community-showcase.scss'];

    /** No filters: the grey shapes before a list, the places of an online event's registration (after 28 February 2027, docs/TODO.md) */
    private const array ROWS_WITHOUT_FADE = ['components/PuzzleSearch.html.twig', '_registration_rounds_choice.html.twig'];

    public function testEveryRowOfPillsThatSlidesKnowsItsEdges(): void
    {
        $rows = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.twig')->contains('/class="filter-bar[ {"]/') as $file) {
            preg_match_all('/<\w+ class="filter-bar[ {"].*/', $file->getContents(), $found);
            $rows[$file->getRelativePathname()] = array_filter($found[0], static fn (string $row): bool => str_contains($row, 'scroll-tabs') === false);
        }

        self::assertArrayHasKey('filters/_bar.html.twig', $rows);
        self::assertEqualsCanonicalizing(self::ROWS_WITHOUT_FADE, array_keys(array_filter($rows)), 'Take filters/_bar.html.twig or filters/_one_of_few.html.twig (`slides`)');
    }

    public function testNoRowEndsInAPaintedGround(): void
    {
        $painted = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../assets/styles')->name('*.scss')->notName(self::OVER_PICTURES) as $file) {
            if (preg_match('/linear-gradient\((?:to (?:left|right)|90deg|270deg),[^;]*rgba\(\$(?:card|page|raised|white|body-bg),\s*0\)/', $file->getContents(), $found) === 1) {
                $painted[] = $file->getRelativePathname() . ': ' . $found[0];
            }
        }

        self::assertSame([], $painted, 'Take the mixin fades-where-it-goes-on (docs/design-system/switches-and-tabs.md)');
    }
}
