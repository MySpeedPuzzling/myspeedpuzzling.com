<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedWeight;

/**
 * The stored weight after the 2026-12-09 re-tune (docs/features/home-feed/ranking.md): beating one's own time on a
 * puzzle by 10 % is a card candidate (1), no longer "big" (2) - the rest as before
 */
final class FeedWeightTest extends TestCase
{
    public function testBeatingTheOwnTimeByTenPercentIsWeightOne(): void
    {
        self::assertSame(FeedWeight::CARD, FeedWeight::of(new FeedFacts(ownBestPrevious: 1000), 900, false));
        self::assertSame(FeedWeight::PLAIN, FeedWeight::of(new FeedFacts(ownBestPrevious: 1000), 950, false));
        // With a personal best on the piece count it stays big
        self::assertSame(FeedWeight::BIG, FeedWeight::of(new FeedFacts(pbPrevious: 1000, ownBestPrevious: 1000), 900, false));
    }

    public function testTheOtherRulesAreUnchanged(): void
    {
        self::assertSame(FeedWeight::RARE, FeedWeight::of(new FeedFacts(rank: 1, of: 10, puzzleRecord: true), 900, false));
        self::assertSame(FeedWeight::RARE, FeedWeight::of(new FeedFacts(nthResult: 100), null, false));
        self::assertSame(FeedWeight::BIG, FeedWeight::of(new FeedFacts(rank: 3, of: 10), 900, false));
        self::assertSame(FeedWeight::BIG, FeedWeight::of(new FeedFacts(nthOfBrand: 50), 900, false));
        self::assertSame(FeedWeight::CARD, FeedWeight::of(new FeedFacts(rank: 4, of: 40), 900, false));
        self::assertSame(FeedWeight::CARD, FeedWeight::of(new FeedFacts(), 900, true));
        self::assertSame(FeedWeight::PLAIN, FeedWeight::of(new FeedFacts(firstTry: true, firstResult: true), 900, false));
    }
}
