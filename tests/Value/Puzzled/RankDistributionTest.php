<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\Puzzled;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\Puzzled\RankDistribution;
use SpeedPuzzling\Web\Value\PuzzledTier;

final class RankDistributionTest extends TestCase
{
    public function testPercentRankLikePostgres(): void
    {
        // percent_rank() over (0, 0, 0.5, 0.5, 1): (rank - 1) / (n - 1)
        $distribution = RankDistribution::of([0.5, 0, 1, 0.5, 0]);

        self::assertSame(['n' => 5, 'v' => [0.0, 0.5, 1.0], 'lt' => [0, 2, 4]], $distribution->toArray());
        self::assertSame(0.0, $distribution->percentRank(0.0));
        self::assertSame(0.5, $distribution->percentRank(0.5));
        self::assertSame(1.0, $distribution->percentRank(1.0));
        // A value nobody has: everybody with less counts
        self::assertSame(4, $distribution->countBelow(0.7));
        self::assertSame(1.0, $distribution->percentRank(0.7));
        self::assertSame(5, $distribution->countBelow(2.0));
        // Past every stored value (a recap newer than the snapshot): rank 1, never 5 / 4
        self::assertSame(1.0, $distribution->percentRank(2.0));
    }

    public function testAPopulationOfOneRanksZero(): void
    {
        self::assertSame(0.0, RankDistribution::of([3])->percentRank(3.0));
        self::assertSame(0.0, RankDistribution::of([])->percentRank(1.0));
    }

    public function testRoundTripThroughJson(): void
    {
        $distribution = RankDistribution::of([0.333333, 0.25, 1, 7]);
        $stored = json_decode((string) json_encode($distribution->toArray()), true);
        self::assertIsArray($stored);

        self::assertEquals($distribution, RankDistribution::fromArray($stored));
    }

    public function testTiers(): void
    {
        self::assertSame(PuzzledTier::Community, PuzzledTier::fromSolves(0));
        self::assertSame(PuzzledTier::Single, PuzzledTier::fromSolves(1));
        self::assertSame(PuzzledTier::Short, PuzzledTier::fromSolves(2));
        self::assertSame(PuzzledTier::Short, PuzzledTier::fromSolves(4));
        self::assertSame(PuzzledTier::Full, PuzzledTier::fromSolves(5));
    }
}
