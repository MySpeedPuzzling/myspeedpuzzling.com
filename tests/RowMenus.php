<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Assert;
use SpeedPuzzling\Web\Services\PuzzleRowMenus;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A page of puzzle rows with every list behind ⋯ opened (docs/design-system/action-lists.md "In a long list"): the page itself has
 * only numbers there. A test that looks for a line - above all one that says a line is not there - asks this page. That the browser
 * makes the very same lists is PuzzleRowMenusTest's.
 */
final class RowMenus
{
    public static function opened(Crawler $page): Crawler
    {
        $rows = $page->filter('[data-puzzle-id]')->reduce(static fn (Crawler $row): bool => $row->filter('ul[data-lines]')->count() === 1);
        Assert::assertGreaterThan(0, $rows->count(), 'No row of this page has a list behind ⋯');
        $values = $rows->each(static function (Crawler $row): array {
            $menu = $row->filter('ul[data-lines]');

            return [
                PuzzleRowMenus::PUZZLE => $row->attr('data-puzzle-id'),
                PuzzleRowMenus::ITEM => $menu->attr('data-item'),
                PuzzleRowMenus::OFFER => $menu->attr('data-offer'),
                PuzzleRowMenus::LOAN => $menu->attr('data-loan'),
                PuzzleRowMenus::PERSON => $menu->attr('data-person'),
                PuzzleRowMenus::RESERVED_FOR => $menu->attr('data-reserved-for'),
                PuzzleRowMenus::LOAN_WITH => $menu->attr('data-loan-with'),
                PuzzleRowMenus::NAME => $row->filter('.puzzle-row-name')->text(),
            ];
        });

        $html = $page->outerHtml();
        Assert::assertSame(1, preg_match('~<template id="row-menu-lines"[^>]*>(.*?)</template>~s', $html, $kept), 'The lines are not on the page');
        preg_match_all('~<li>.*?</li>~s', $kept[1], $lines);
        // Nobody reads them there, and a line would be found twice
        $html = str_replace($kept[0], '', $html);
        $at = 0;

        $opened = preg_replace_callback(
            '~(<ul[^>]*\sdata-lines="([^"]*)"[^>]*>)(.*?)(</ul>)~s',
            static function (array $menu) use ($lines, $values, &$at): string {
                $here = array_map(static fn (null|string $value): string => htmlspecialchars($value ?? ''), $values[$at++]);
                $parts = array_map(
                    static function (string $numbers) use ($lines, $here): string {
                        $these = $numbers === '' ? [] : array_map(intval(...), explode(' ', $numbers));
                        Assert::assertSame([], array_diff($these, array_keys($lines[0])), 'A line that is not on the page');

                        return strtr(implode('', array_map(static fn (int $number): string => $lines[0][$number], $these)), $here);
                    },
                    explode('|', $menu[2]),
                );

                return $menu[1] . $parts[0] . str_replace('</div>', ($parts[1] ?? '') . '</div>', $menu[3]) . $menu[4];
            },
            $html,
        );
        Assert::assertSame(count($values), $at);

        return new Crawler($opened, $page->getUri(), $page->getBaseHref());
    }
}
