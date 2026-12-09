<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\Puzzled;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\Puzzled\RecapColours;
use SpeedPuzzling\Web\Results\Puzzled\RecapColourTile;
use SpeedPuzzling\Web\Results\Puzzled\RecapCommunity;
use SpeedPuzzling\Web\Results\Puzzled\RecapPuzzle;
use SpeedPuzzling\Web\Results\Puzzled\RecapPuzzleOnDay;
use SpeedPuzzling\Web\Results\Puzzled\YearRecap;
use SpeedPuzzling\Web\Value\Puzzled\StoryPlan;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use SpeedPuzzling\Web\Value\PuzzledTier;

final class StoryPlanTest extends TestCase
{
    public function testAFullYearWithEveryFact(): void
    {
        self::assertSame(
            ['intro', 'pieces', 'hours', 'calendar', 'colours', 'first_last', 'biggest', 'together', 'last_piece', 'community', 'share'],
            StoryPlan::of(self::recap(solves: 40))->slides,
        );
    }

    public function testAMissingFactSkipsItsSlide(): void
    {
        $slides = StoryPlan::of(self::recap(solves: 40, colours: false, seconds: 600, together: false))->slides;

        self::assertNotContains('colours', $slides);
        self::assertNotContains('hours', $slides);
        self::assertNotContains('together', $slides);
        self::assertContains('calendar', $slides);
    }

    public function testFullWithoutAPersonalitySaysSeeYou(): void
    {
        $slides = StoryPlan::of(self::recap(solves: 40, personality: false))->slides;

        self::assertNotContains('last_piece', $slides);
        self::assertContains('see_you', $slides);
    }

    public function testAShortYearHasNoPersonality(): void
    {
        $slides = StoryPlan::of(self::recap(solves: 3))->slides;

        self::assertSame(PuzzledTier::Short, StoryPlan::of(self::recap(solves: 3))->tier);
        self::assertNotContains('last_piece', $slides);
        self::assertContains('see_you', $slides);
        self::assertContains('pieces', $slides);
    }

    public function testASingleYearIsGentle(): void
    {
        self::assertSame(['intro', 'single', 'hours', 'together', 'see_you', 'community', 'share'], StoryPlan::of(self::recap(solves: 1))->slides);
    }

    public function testACommunityYearInvites(): void
    {
        self::assertSame(['intro', 'community', 'invite', 'share'], StoryPlan::of(self::recap(solves: 0))->slides);
        self::assertSame(['intro', 'invite', 'share'], StoryPlan::of(null)->slides);
    }

    public function testOneDayIsNoBookends(): void
    {
        $day = new RecapPuzzleOnDay(self::puzzle('a'), new DateTimeImmutable('2026-03-01'));

        self::assertNotContains('first_last', StoryPlan::of(self::recap(solves: 6, first: $day, last: $day))->slides);
    }

    public function testHours(): void
    {
        $plan = StoryPlan::of(self::recap(solves: 40, seconds: 101 * 3600 + 600));

        self::assertSame(101, $plan->hours);
        self::assertSame(4, $plan->hoursDays);
        self::assertSame(5, $plan->hoursRest);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function providePieces(): iterable
    {
        yield 'big' => [76434];
        yield 'small' => [500];
        yield 'odd' => [1001];
        yield 'tiny' => [7];
    }

    #[DataProvider('providePieces')]
    public function testTheGuessHasThreeDifferentAboutAnswersOneRight(int $pieces): void
    {
        $guess = StoryPlan::guess($pieces);
        self::assertNotNull($guess);
        self::assertCount(3, $guess);

        $values = array_column($guess, 'pieces');
        self::assertCount(3, array_unique($values));
        $sorted = $values;
        sort($sorted);
        self::assertSame($sorted, $values, 'ascending');

        $right = array_values(array_filter($guess, static fn (array $answer): bool => $answer['correct']));
        self::assertCount(1, $right);
        self::assertSame(StoryPlan::roughly($pieces), $right[0]['pieces']);
    }

    /**
     * The line after a pick says how it relates to the truth - the coordinator picked "About 26,000" of 51,999 pieces
     * and was told "Close!". The right answer (52,000, rounded above the truth) is still "right".
     */
    public function testTheGuessFeedbackFollowsTheChoice(): void
    {
        $guess = StoryPlan::guess(51999);
        self::assertNotNull($guess);

        self::assertSame(
            [[26000, 'more'], [52000, 'right'], [100000, 'less']],
            array_map(static fn (array $answer): array => [$answer['pieces'], $answer['feedback']], $guess),
        );

        foreach ([76434, 500, 1001, 7] as $pieces) {
            foreach (StoryPlan::guess($pieces) ?? [] as $answer) {
                $expected = $answer['correct'] ? 'right' : ($answer['pieces'] < $pieces ? 'more' : 'less');
                self::assertSame($expected, $answer['feedback'], "{$pieces}: {$answer['pieces']}");
            }
        }
    }

    public function testRoughly(): void
    {
        self::assertSame(76000, StoryPlan::roughly(76434));
        self::assertSame(150000, StoryPlan::roughly(152868));
        self::assertSame(1200, StoryPlan::roughly(1234));
        self::assertSame(87, StoryPlan::roughly(87));
    }

    public function testNoGuessForAlmostNoPieces(): void
    {
        self::assertNull(StoryPlan::guess(2));
    }

    private static function puzzle(string $id): RecapPuzzle
    {
        return new RecapPuzzle($id, 'Puzzle ' . $id, 'Brand', null, 1000);
    }

    private static function recap(
        int $solves,
        bool $colours = true,
        int $seconds = 36000,
        bool $together = true,
        bool $personality = true,
        null|RecapPuzzleOnDay $first = null,
        null|RecapPuzzleOnDay $last = null,
    ): YearRecap {
        $has = $solves > 0;

        return new YearRecap(
            playerId: '018d0000-0000-0000-0000-000000000001',
            year: 2026,
            tier: PuzzledTier::fromSolves($solves),
            computedAt: new DateTimeImmutable('2026-10-14'),
            solves: $solves,
            pieces: $solves * 1000,
            seconds: $has ? $seconds : 0,
            distinctPuzzles: $solves,
            brands: $has ? 2 : 0,
            activeDays: $solves,
            firstTries: 0,
            months: $has ? [$solves, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0] : null,
            bestMonth: $has ? 1 : null,
            streak: null,
            covers: $has ? [self::puzzle('a')] : [],
            first: $first ?? ($has ? new RecapPuzzleOnDay(self::puzzle('a'), new DateTimeImmutable('2026-01-02')) : null),
            last: $last ?? ($has ? new RecapPuzzleOnDay(self::puzzle('b'), new DateTimeImmutable('2026-01-09')) : null),
            biggest: $has ? self::puzzle('a') : null,
            speed: null,
            coPuzzlers: [],
            events: $together && $has ? [new \SpeedPuzzling\Web\Results\Puzzled\RecapEvent('c', 'Cup', 'cup', null, 'cz', new DateTimeImmutable('2026-01-02'), \SpeedPuzzling\Web\Value\DatePrecision::Day, 1)] : [],
            colours: $colours && $has ? new RecapColours([new RecapColourTile('a', 'puzzles/a.jpg', '#ff0000')], ['red' => 1.0], []) : null,
            themes: [],
            personality: $personality && $solves >= 5 ? PuzzledPersonality::Zen : null,
            personalityReason: $personality && $solves >= 5 ? new \SpeedPuzzling\Web\Results\Puzzled\RecapPersonalityReason(4, $solves) : null,
            personalityOneIn: $personality && $solves >= 5 ? 9 : null,
            percentile: null,
            community: new RecapCommunity(100, 1000, 500000, []),
        );
    }
}
