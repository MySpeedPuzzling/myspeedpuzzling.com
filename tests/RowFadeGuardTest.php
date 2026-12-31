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
