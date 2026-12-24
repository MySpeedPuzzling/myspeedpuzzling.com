<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Component\DomCrawler\Crawler;

/**
 * What opens on a tap (templates/_fold.html.twig, DESIGN.md "The Fold Rule"): a real <details> with one title as its first
 * child, nothing to tap inside the title - and the ids links point to.
 */
trait FoldAssertions
{
    /**
     * @param list<string> $ids of the folds in their order: linked from elsewhere, never renamed
     */
    private static function assertFolds(array $ids, Crawler $folds): void
    {
        self::assertSame($ids, $folds->each(static function (Crawler $fold): string {
            $id = (string) $fold->attr('id');
            self::assertSame('details', $fold->nodeName(), $id);
            self::assertSame('summary', $fold->children()->first()->nodeName(), $id);
            // Its own line only: a card inside may fold too
            $line = $fold->children('summary');
            self::assertCount(1, $line, $id);
            self::assertCount(0, $line->filter('a, button'), $id);
            self::assertNotSame('', trim($line->text()), $id);
            self::assertNull($fold->attr('open'), $id);

            return $id;
        }));
    }
}
