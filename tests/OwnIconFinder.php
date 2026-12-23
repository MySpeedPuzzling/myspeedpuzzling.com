<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Value\OwnIcons;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Finds an icon of our own set (docs/design-system/icons.md) on a page by its drawing: the markup does not name it.
 */
final class OwnIconFinder
{
    /**
     * @return Crawler the `<i>` elements that draw this icon
     */
    public static function find(Crawler $page, string $name): Crawler
    {
        $drawing = self::shapes(OwnIcons::DRAWINGS[$name]);

        return $page->filter('.own-icon')->reduce(
            static fn (Crawler $icon): bool => self::shapes($icon->html()) === $drawing,
        );
    }

    /**
     * The numbers of the shapes alone: a parsed page writes the same tags in another way.
     *
     * @return list<string>
     */
    private static function shapes(string $svg): array
    {
        preg_match_all('/ (?:d|cx|cy|r|x|y|rx)="[^"]*"/', (string) preg_replace('/<svg[^>]*>/', '', $svg), $shapes);

        return $shapes[0];
    }
}
