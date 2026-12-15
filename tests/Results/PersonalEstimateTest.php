<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\CollectionDifficultyRank;
use SpeedPuzzling\Web\Results\PersonalEstimate;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\EstimateBasis;
use SpeedPuzzling\Web\Value\OwnBestOutlook;

/**
 * How a personal estimate is shown (docs/features/insights/estimates.md): its rounded time and windows, what is
 * marked as estimated, and the puzzle page's collection context.
 */
final class PersonalEstimateTest extends TestCase
{
    public function testOnlyAMeasuredPuzzleIsNotMarkedAsEstimated(): void
    {
        // A measured 500 on a steady player
        $measured = self::estimate(EstimateBasis::Measured, 3600, 3420, 3840, 3240, 4080);
        self::assertFalse($measured->isEstimated());

        // A picture-only estimate is marked as estimated
        $picture = self::estimate(EstimateBasis::Picture, 3600, 3060, 4200, 2520, 4680);
        self::assertTrue($picture->isEstimated());
    }

    public function testTheShownTimeAndWindows(): void
    {
        $estimate = self::estimate(EstimateBasis::Measured, 3520, 3300, 3780, 3120, 4020);

        self::assertSame(3600, $estimate->roundedSeconds(), '58:40 → 1 h');
        self::assertSame([3300, 3780], [$estimate->window()?->lowSeconds, $estimate->window()?->highSeconds]);
        self::assertSame([3120, 4020], [$estimate->range80()?->lowSeconds, $estimate->range80()?->highSeconds]);
    }

    public function testACommunityTimeHasNoWindow(): void
    {
        $community = new PersonalEstimate('p', 500, EstimateBasis::Community, null, 7, DifficultyTier::Hard, false, communitySeconds: 3470, communityPlayers: 312);

        self::assertTrue($community->isCommunity());
        self::assertFalse($community->isEstimated());
        self::assertSame(3470, $community->seconds());
        self::assertSame(3600, $community->roundedSeconds());
        self::assertNull($community->window());
        self::assertNull($community->range80());
        self::assertSame(312, $community->basisCount());
    }

    public function testTheCollectionContextIsSaidOnlyWhenWorthSaying(): void
    {
        self::assertSame(['hardest' => true, 'rank' => 2], (new CollectionDifficultyRank(true, harder: 1, easier: 10, others: 11))->context());
        self::assertSame(['hardest' => true, 'rank' => 1], (new CollectionDifficultyRank(true, harder: 0, easier: 6, others: 6))->context());
        self::assertSame(['hardest' => false, 'rank' => 3], (new CollectionDifficultyRank(true, harder: 9, easier: 2, others: 11))->context());
        // In the middle of the pack
        self::assertNull((new CollectionDifficultyRank(true, harder: 5, easier: 5, others: 10))->context());
        // Too few of that size to rank
        self::assertNull((new CollectionDifficultyRank(true, harder: 0, easier: 3, others: 3))->context());
        // Not in the player's collection
        self::assertNull((new CollectionDifficultyRank(false, harder: 0, easier: 10, others: 10))->context());
    }

    public function testATimeNoBetterThanTheOwnBestLeadsWithTheBest(): void
    {
        $repeat = self::estimate(EstimateBasis::YourSolves, 2995, 2860, 3118, 2734, 3242, best: 2955);
        self::assertSame(OwnBestOutlook::BarHigh, $repeat->ownBest());
        self::assertTrue($repeat->leadsWithOwnBest());

        $faster = self::estimate(EstimateBasis::YourSolves, 2995, 2860, 3118, 2734, 3242, best: 3600);
        self::assertSame(OwnBestOutlook::Likely, $faster->ownBest());
        self::assertFalse($faster->leadsWithOwnBest());

        // Never solved by the player, or nothing known about the best time: the estimate as it always was
        self::assertNull(self::estimate(EstimateBasis::Measured, 2995, 2860, 3118, 2734, 3242)->ownBest());
        self::assertFalse(self::estimate(EstimateBasis::YourSolves, 2995, 2860, 3118, 2734, 3242)->leadsWithOwnBest());
    }

    private static function estimate(EstimateBasis $basis, int $seconds, int $low, int $high, int $low80, int $high80, null|int $best = null): PersonalEstimate
    {
        return new PersonalEstimate(
            'p',
            500,
            $basis,
            new TimePredictionResult($seconds, $low, $high, 1.0, range80LowSeconds: $low80, range80HighSeconds: $high80),
            $basis === EstimateBasis::Measured ? 12 : 0,
            DifficultyTier::Average,
            $basis->isEstimated(),
            bestSeconds: $best,
        );
    }
}
