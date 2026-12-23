<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Component\DomCrawler\Crawler;

/**
 * A page that says one thing (templates/_one_thing.html.twig, DESIGN.md "The One Thing Page Rule"): one icon, one title,
 * one sentence, one main button, at most one quiet way out - no card, no notice box and no way back beside it.
 */
trait OneThingPageAssertions
{
    /**
     * @return Crawler the block itself
     */
    private static function assertSaysOneThing(Crawler $page, string $testId, string $title, string $buttonUrl, null|string $quietUrl = null): Crawler
    {
        $block = $page->filter('.one-thing');
        self::assertCount(1, $block, $testId);
        self::assertSame($testId, $block->attr('data-testid'));
        self::assertCount(1, $page->filter('h1'), $testId);
        self::assertSame($title, trim($block->filter('h1')->text()));
        self::assertCount(1, $block->filter('.one-thing-icon')->children(), $testId);
        self::assertNotSame('', trim($block->filter('.one-thing-text')->text()));
        self::assertSame([$buttonUrl], $block->filter('.btn')->each(static fn (Crawler $button): string => (string) $button->attr('href')), $testId);
        self::assertSame(
            $quietUrl === null ? [] : [$quietUrl],
            $block->filter('a:not(.btn)')->each(static fn (Crawler $link): string => (string) $link->attr('href')),
            $testId,
        );
        self::assertCount(0, $block->filter('.card, .alert, .web-back'), $testId);
        self::assertNull($block->closest('.card'), $testId);

        return $block;
    }
}
