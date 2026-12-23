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
     * @param null|string $testId of the block; null where only its form has one
     * @param null|string $buttonUrl where the main button leads: a link's address or its form's action; null = no button
     * @param null|string $quietUrl the quiet way out: a link's address or its form's action; an address ending in "/" (but not only "/") = with some token behind it
     * @return Crawler the block itself
     */
    private static function assertSaysOneThing(Crawler $page, null|string $testId, string $title, null|string $buttonUrl, null|string $quietUrl = null): Crawler
    {
        $block = $page->filter('.one-thing');
        self::assertCount(1, $block, $title);
        self::assertSame($testId, $block->attr('data-testid'), $title);
        self::assertCount(1, $page->filter('h1'), $title);
        self::assertSame($title, trim($block->filter('h1')->text()));
        self::assertCount(1, $block->filter('.one-thing-icon > *, .one-thing-picture'), $title);
        self::assertNotSame('', trim($block->filter('.one-thing-text')->text()));

        $button = $block->filter('.btn');
        self::assertCount($buttonUrl === null ? 0 : 1, $button, $title);

        if ($buttonUrl !== null) {
            self::assertSame($buttonUrl, $button->nodeName() === 'button' ? $button->closest('form[method="post"]')?->attr('action') : $button->attr('href'), $title);
        }

        $quiet = $block->filter('.one-thing-quiet');
        self::assertCount(0, $block->filter('a:not(.btn):not(.one-thing-quiet)'), $title);
        self::assertCount($quietUrl === null ? 0 : 1, $quiet, $title);

        if ($quietUrl !== null) {
            $isPrefix = $quietUrl !== '/' && str_ends_with($quietUrl, '/');
            $href = (string) ($quiet->nodeName() === 'button' ? $quiet->closest('form[method="post"]')?->attr('action') : $quiet->attr('href'));
            self::assertSame($quietUrl, $isPrefix ? substr($href, (int) strpos($href, '/en/'), strlen($quietUrl)) : $href, $title);
        }

        self::assertCount(0, $block->filter('.card, .alert, .web-back'), $title);
        self::assertNull($block->closest('.card'), $title);

        return $block;
    }
}
