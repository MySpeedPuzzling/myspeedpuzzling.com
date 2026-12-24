<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A list a Live component filters or sorts keeps its old rows and fades them (`ls-list`, DESIGN.md "The Loading Rule"). No
 * wheel for the whole component beside it, and nothing fades while a button brings more rows - so its wheel turns for every
 * action that does ("Show all" too; `_loading.scss` looks for `data-show-more-wheel`).
 */
final class LoadingListGuardTest extends TestCase
{
    public function testNoWheelForAWholeComponentAndEveryShowMoreHasItsOwn(): void
    {
        $wheels = [];
        $fading = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.twig') as $file) {
            $template = $file->getContents();

            // Words for a screen reader are fine, a wheel is not; one in a button waits for its own action()
            if (preg_match('#<[^>]*spinner-border[^>]*data-loading="(?!action\(|\{\{ loading)|data-loading="show"[^>]*>\s*<span[^>]*spinner-border#', $template) === 1) {
                $wheels[] = $file->getRelativePathname();
            }

            if (
                (str_contains($template, "'data-live-action-param': 'showAllRows'") && !str_contains($template, '|action(showAllRows)|removeClass(d-none)'))
                || preg_match('#<[^>]*spinner-border(?![^>]*data-show-more-wheel)[^>]*data-loading="action\((showMore|showAll|loadMore|revealGap)#', $template) === 1
            ) {
                $fading[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $wheels, 'Put `ls-list` around the rows and their number instead of a wheel.');
        self::assertSame([], $fading, 'The list would fade while its button brings more rows.');
    }
}
