<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetComparisonResults;
use SpeedPuzzling\Web\Results\ComparisonTimeRow;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\ComparisonCriteria;
use SpeedPuzzling\Web\Value\ComparisonKind;
use SpeedPuzzling\Web\Value\ComparisonSubjectRef;
use SpeedPuzzling\Web\Value\DatePrecision;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetComparisonResultsTest extends KernelTestCase
{
    use ComparisonSeeding;

    private GetComparisonResults $query;
    private DateTimeImmutable $now;
    private string $anna;
    private string $ben;
    private string $cleo;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(GetComparisonResults::class);
        $this->now = self::getContainer()->get(ClockInterface::class)->now();
        $this->anna = $this->seedPlayer('Anna');
        $this->ben = $this->seedPlayer('Ben');
        $this->cleo = $this->seedPlayer('Cleo');
    }

    public function testBestTimeFirstTryAndAttemptsPerSubjectAndPuzzle(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $firstTry = $this->seedTime($this->anna, $puzzle, 2400, $this->daysAgo(30), firstAttempt: true);
        $best = $this->seedTime($this->anna, $puzzle, 1800, $this->daysAgo(10));
        $this->seedTime($this->anna, $puzzle, 2000, $this->daysAgo(5));
        $this->seedTime($this->ben, $puzzle, 2100, $this->daysAgo(3));

        $rows = $this->rows([$this->anna, $this->ben]);

        $anna = $rows[$this->key($this->anna, $puzzle)];
        self::assertSame(3, $anna->attempts);
        self::assertSame(1800, $anna->bestSeconds);
        self::assertSame($best, $anna->bestTimeId);
        self::assertSame($this->daysAgo(10)->format('Y-m-d H:i:s'), $anna->bestDay->format('Y-m-d H:i:s'));
        self::assertSame(2400, $anna->firstTrySeconds);
        self::assertSame($firstTry, $anna->firstTryTimeId);
        self::assertSame($this->daysAgo(30)->format('Y-m-d'), $anna->firstTryDay?->format('Y-m-d'));
        self::assertSame(500, $anna->piecesCount);
        self::assertTrue($anna->subject->equals(ComparisonSubjectRef::player($this->anna)));

        $ben = $rows[$this->key($this->ben, $puzzle)];
        self::assertSame(1, $ben->attempts);
        self::assertNull($ben->firstTrySeconds, 'No time flagged as a first try');
        self::assertNull($ben->firstTryTimeId);
        self::assertNull($ben->firstTryDay);
    }

    public function testSuspiciousAndTimelessTimesDoNotCount(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $this->seedTime($this->anna, $puzzle, 900, $this->daysAgo(4), suspicious: true);
        $this->seedTime($this->anna, $puzzle, null, $this->daysAgo(3));
        $valid = $this->seedTime($this->anna, $puzzle, 1500, $this->daysAgo(2));
        $this->seedTime($this->ben, $puzzle, 1600, $this->daysAgo(2));
        // Ben's only time on the second puzzle is suspicious - the puzzle is solved by Anna alone
        $second = $this->seedPuzzle(500);
        $this->seedTime($this->anna, $second, 1500, $this->daysAgo(2));
        $this->seedTime($this->ben, $second, 1000, $this->daysAgo(2), suspicious: true);

        $rows = $this->rows([$this->anna, $this->ben]);

        $anna = $rows[$this->key($this->anna, $puzzle)];
        self::assertSame(1, $anna->attempts);
        self::assertSame($valid, $anna->bestTimeId);
        self::assertArrayNotHasKey($this->key($this->anna, $second), $rows, 'Solved by both = Ben must have a valid time');
    }

    public function testEqualBestTimesPickTheEarliestAndLegacyDuplicateFirstTriesTheEarliest(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $sameDay = $this->daysAgo(8);
        $this->seedTime($this->anna, $puzzle, 1700, $this->daysAgo(2));
        $earliestBest = $this->seedTime($this->anna, $puzzle, 1700, $this->daysAgo(6));
        // Two times flagged as a first try on the same finish day: the one tracked first counts
        $this->seedTime($this->anna, $puzzle, 2500, $sameDay, firstAttempt: true, trackedAt: $sameDay->modify('+2 hours'));
        $earliestFirstTry = $this->seedTime($this->anna, $puzzle, 2600, $sameDay, firstAttempt: true, trackedAt: $sameDay->modify('+1 hour'));
        $this->seedTime($this->ben, $puzzle, 1600, $this->daysAgo(2));

        $anna = $this->rows([$this->anna, $this->ben])[$this->key($this->anna, $puzzle)];

        self::assertSame($earliestBest, $anna->bestTimeId);
        self::assertSame($earliestFirstTry, $anna->firstTryTimeId);
        self::assertSame(2600, $anna->firstTrySeconds);
    }

    public function testDayFallsBackToTrackedAt(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $this->seedTime($this->anna, $puzzle, 1700, $this->daysAgo(400), trackedAt: $this->daysAgo(20), finishedAtIsNull: true);
        $this->seedTime($this->ben, $puzzle, 1600, $this->daysAgo(2));

        $anna = $this->rows([$this->anna, $this->ben])[$this->key($this->anna, $puzzle)];

        self::assertSame($this->daysAgo(20)->format('Y-m-d'), $anna->bestDay->format('Y-m-d'));
    }

    public function testFirstTriesFilterAppliesBeforeAggregating(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $annaFirst = $this->seedTime($this->anna, $puzzle, 2400, $this->daysAgo(30), firstAttempt: true);
        $this->seedTime($this->anna, $puzzle, 1200, $this->daysAgo(10));
        $this->seedTime($this->ben, $puzzle, 2000, $this->daysAgo(20), firstAttempt: true);
        // Cleo never had a first try on it: with first tries only she has nothing here
        $this->seedTime($this->cleo, $puzzle, 1000, $this->daysAgo(20));

        $criteria = ComparisonCriteria::fromUserInput(subjectCount: 3, isMember: true, show: 'all', times: 'first');
        $rows = $this->rows([$this->anna, $this->ben, $this->cleo], $criteria);

        $anna = $rows[$this->key($this->anna, $puzzle)];
        self::assertSame(1, $anna->attempts, 'Only first tries are aggregated');
        self::assertSame(2400, $anna->bestSeconds, '"Best" is the best within the filter');
        self::assertSame($annaFirst, $anna->bestTimeId);
        self::assertSame($annaFirst, $anna->firstTryTimeId);
        self::assertArrayNotHasKey($this->key($this->cleo, $puzzle), $rows);
    }

    public function testPeriodFilterAppliesBeforeAggregating(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $this->seedTime($this->anna, $puzzle, 1000, $this->daysAgo(200));
        $recent = $this->seedTime($this->anna, $puzzle, 1500, $this->daysAgo(20));
        $this->seedTime($this->ben, $puzzle, 1600, $this->daysAgo(10));
        // Ben solved this one only long ago - outside the period it is Anna's alone
        $old = $this->seedPuzzle(1000);
        $this->seedTime($this->anna, $old, 3000, $this->daysAgo(10));
        $this->seedTime($this->ben, $old, 3100, $this->daysAgo(150));

        $criteria = ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: false, period: '3m');
        $rows = $this->rows([$this->anna, $this->ben], $criteria);

        $anna = $rows[$this->key($this->anna, $puzzle)];
        self::assertSame(1500, $anna->bestSeconds);
        self::assertSame($recent, $anna->bestTimeId);
        self::assertSame(1, $anna->attempts);
        self::assertArrayNotHasKey($this->key($this->anna, $old), $rows);

        $custom = ComparisonCriteria::fromUserInput(
            subjectCount: 2,
            isMember: true,
            period: 'custom',
            from: $this->daysAgo(250)->format('Y-m-d'),
            to: $this->daysAgo(100)->format('Y-m-d'),
        );
        $rows = $this->rows([$this->anna, $this->ben], $custom);

        self::assertSame([], $rows, 'Between 250 and 100 days ago Anna and Ben share nothing');
    }

    public function testShowFilterKeepsPuzzlesSolvedByEnoughSubjects(): void
    {
        $byAll = $this->seedPuzzle(500);
        $byTwo = $this->seedPuzzle(500);
        $byOne = $this->seedPuzzle(500);

        foreach ([$this->anna, $this->ben, $this->cleo] as $player) {
            $this->seedTime($player, $byAll, 1500, $this->daysAgo(5));
        }

        $this->seedTime($this->anna, $byTwo, 1500, $this->daysAgo(5));
        $this->seedTime($this->cleo, $byTwo, 1500, $this->daysAgo(5));
        $this->seedTime($this->ben, $byOne, 1500, $this->daysAgo(5));

        $players = [$this->anna, $this->ben, $this->cleo];

        self::assertEqualsCanonicalizing([$byAll], $this->puzzles($players, ComparisonCriteria::fromUserInput(subjectCount: 3, isMember: false, show: 'everyone')));
        self::assertEqualsCanonicalizing([$byAll, $byTwo], $this->puzzles($players, ComparisonCriteria::fromUserInput(subjectCount: 3, isMember: false)));
        self::assertEqualsCanonicalizing([$byAll, $byTwo, $byOne], $this->puzzles($players, ComparisonCriteria::fromUserInput(subjectCount: 3, isMember: false, show: 'all')));
    }

    public function testPuzzleFiltersAndHiddenPuzzles(): void
    {
        $brand = $this->seedManufacturer('Comparison Brand');
        $other = $this->seedManufacturer('Other Brand');
        $small = $this->seedPuzzle(300, manufacturerId: $brand);
        $medium = $this->seedPuzzle(500, manufacturerId: $brand);
        $mediumOther = $this->seedPuzzle(500, manufacturerId: $other);
        $large = $this->seedPuzzle(1000, manufacturerId: $brand);
        $hidden = $this->seedPuzzle(500, manufacturerId: $brand, hideUntil: $this->now->modify('+30 days'));
        $this->seedDifficulty($medium, 3);
        $this->seedDifficulty($large, 5);
        // $small and $mediumOther are not rated yet

        foreach ([$small, $medium, $mediumOther, $large, $hidden] as $puzzle) {
            $this->seedTime($this->anna, $puzzle, 1500, $this->daysAgo(5));
            $this->seedTime($this->ben, $puzzle, 1600, $this->daysAgo(5));
        }

        $players = [$this->anna, $this->ben];

        self::assertEqualsCanonicalizing([$small, $medium, $mediumOther, $large], $this->puzzles($players, ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: false)), 'A puzzle hidden until later is never compared');
        self::assertEqualsCanonicalizing([$medium, $mediumOther], $this->puzzles($players, ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: false, pieces: '500')));
        self::assertEqualsCanonicalizing([$medium, $large], $this->puzzles($players, ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: true, pieces: '400-', brands: [$brand])));
        self::assertEqualsCanonicalizing([$large], $this->puzzles($players, ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: true, difficulty: ['5'])));
        self::assertEqualsCanonicalizing([$small, $mediumOther, $large], $this->puzzles($players, ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: true, difficulty: ['0', '5'])), 'Unrated = no tier computed');
    }

    public function testDifficultyAndNamesAreSelectedOnlyWhenNeeded(): void
    {
        $puzzle = $this->seedPuzzle(500, name: 'Night Owls');
        $this->seedDifficulty($puzzle, 4);
        $this->seedTime($this->anna, $puzzle, 1500, $this->daysAgo(5));
        $this->seedTime($this->ben, $puzzle, 1600, $this->daysAgo(5));

        $plain = $this->rows([$this->anna, $this->ben])[$this->key($this->anna, $puzzle)];
        self::assertNull($plain->difficultyTier);
        self::assertNull($plain->puzzleName);

        $bySort = $this->rows([$this->anna, $this->ben], ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: true, sort: 'difficulty'))[$this->key($this->anna, $puzzle)];
        self::assertSame(4, $bySort->difficultyTier);

        $named = $this->query->forSubjects(
            ComparisonKind::Solo,
            [ComparisonSubjectRef::player($this->anna), ComparisonSubjectRef::player($this->ben)],
            ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: false),
            withPuzzleNames: true,
        );
        self::assertSame('Night Owls', $named[0]->puzzleName);
    }

    public function testWithDifficultySelectsTiersWithoutChangingTheRows(): void
    {
        $rated = $this->seedPuzzle(500);
        $notYetRated = $this->seedPuzzle(500);
        $neverComputed = $this->seedPuzzle(1000);
        $this->seedDifficulty($rated, 5);
        $this->seedDifficulty($notYetRated, null);

        foreach ([$rated, $notYetRated, $neverComputed] as $puzzle) {
            $this->seedTime($this->anna, $puzzle, 1500, $this->daysAgo(5));
            $this->seedTime($this->ben, $puzzle, 1600, $this->daysAgo(4));
        }

        // Solved by Anna alone: still dropped by "puzzles to show", tier or not
        $alone = $this->seedPuzzle(500);
        $this->seedDifficulty($alone, 2);
        $this->seedTime($this->anna, $alone, 1500, $this->daysAgo(5));

        $refs = [ComparisonSubjectRef::player($this->anna), ComparisonSubjectRef::player($this->ben)];
        $criteria = ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: true);
        $plain = $this->query->forSubjects(ComparisonKind::Solo, $refs, $criteria, withPuzzleNames: true);
        $withDifficulty = $this->query->forSubjects(ComparisonKind::Solo, $refs, $criteria, withPuzzleNames: true, withDifficulty: true);

        self::assertCount(6, $withDifficulty);
        self::assertEqualsCanonicalizing(self::summary($plain), self::summary($withDifficulty), 'The same rows, only with tiers');

        $tiers = [];

        foreach ($withDifficulty as $row) {
            $tiers[$row->puzzleId] = $row->difficultyTier;
        }

        self::assertSame(5, $tiers[$rated]);
        self::assertArrayHasKey($notYetRated, $tiers);
        self::assertNull($tiers[$notYetRated], 'Computed, but no tier yet');
        self::assertArrayHasKey($neverComputed, $tiers);
        self::assertNull($tiers[$neverComputed]);
        self::assertArrayNotHasKey($alone, $tiers);

        foreach ($plain as $row) {
            self::assertNull($row->difficultyTier);
        }

        // The difficulty filter still reads unrated as "no tier", with the tier selected anyway
        $unrated = $this->query->forSubjects(ComparisonKind::Solo, $refs, ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: true, difficulty: ['0']), withDifficulty: true);
        self::assertEqualsCanonicalizing(
            [$notYetRated, $neverComputed],
            array_values(array_unique(array_map(static fn(ComparisonTimeRow $row): string => $row->puzzleId, $unrated))),
        );
    }

    public function testSoloComparesSoloTimesAndPairsCompareExactlyThatSetOfPeople(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $annaAndBen = $this->seedTeam([$this->anna, $this->ben]);
        $annaAndCleo = $this->seedTeam([$this->anna, $this->cleo]);

        $this->seedTime($this->anna, $puzzle, 2000, $this->daysAgo(9));
        $this->seedTime($this->ben, $puzzle, 2100, $this->daysAgo(9));
        // Pair times: whoever tracked them, they belong to the pair
        $this->seedTime($this->anna, $puzzle, 1300, $this->daysAgo(8), teamId: $annaAndBen);
        $pairBest = $this->seedTime($this->ben, $puzzle, 1200, $this->daysAgo(7), teamId: $annaAndBen);
        $this->seedTime($this->cleo, $puzzle, 1400, $this->daysAgo(6), teamId: $annaAndCleo);

        $solo = $this->rows([$this->anna, $this->ben]);
        self::assertSame(2000, $solo[$this->key($this->anna, $puzzle)]->bestSeconds, 'Pair times are not solo times');
        self::assertSame(1, $solo[$this->key($this->anna, $puzzle)]->attempts);

        $pairs = $this->query->forSubjects(
            ComparisonKind::Pairs,
            [
                ComparisonSubjectRef::team($annaAndBen),
                ComparisonSubjectRef::team($annaAndCleo),
                // Refs of the other type are ignored
                ComparisonSubjectRef::player($this->anna),
            ],
            ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: false),
        );

        $byRef = [];

        foreach ($pairs as $row) {
            $byRef[$row->subject->toString()] = $row;
        }

        self::assertCount(2, $byRef);
        self::assertSame(1200, $byRef['t-' . $annaAndBen]->bestSeconds);
        self::assertSame($pairBest, $byRef['t-' . $annaAndBen]->bestTimeId);
        self::assertSame(2, $byRef['t-' . $annaAndBen]->attempts);
        self::assertSame(1400, $byRef['t-' . $annaAndCleo]->bestSeconds);
    }

    public function testTimesOfPlayersTheViewerHidesAreLeftOut(): void
    {
        $viewer = $this->seedPlayer('Viewer', userId: 'auth0|comparison-viewer');
        $puzzle = $this->seedPuzzle(500);
        $this->seedTime($this->anna, $puzzle, 1500, $this->daysAgo(5));
        $this->seedTime($this->ben, $puzzle, 1600, $this->daysAgo(5));
        $this->seedBlock($viewer, $this->ben);

        TestingViewer::signIn(self::getContainer(), $viewer);

        // The numbers of the tries are counted under the same conditions
        foreach ([null, 'repeats'] as $times) {
            $rows = $this->rows([$this->anna, $this->ben], ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: true, show: 'all', times: $times));

            self::assertArrayHasKey($this->key($this->anna, $puzzle), $rows);
            self::assertArrayNotHasKey($this->key($this->ben, $puzzle), $rows);
        }
    }

    public function testATryKeepsItsNumberWhateverThePeriod(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $this->seedTime($this->anna, $puzzle, 2400, $this->daysAgo(400), firstAttempt: true);
        $second = $this->seedTime($this->anna, $puzzle, 2000, $this->daysAgo(200));
        $third = $this->seedTime($this->anna, $puzzle, 2100, $this->daysAgo(20));
        $fourth = $this->seedTime($this->anna, $puzzle, 1900, $this->daysAgo(10));

        self::assertSame([$second, 2000], $this->pickedTry('second', $this->anna, $puzzle));
        self::assertSame([$third, 2100], $this->pickedTry('third', $this->anna, $puzzle));
        self::assertSame([$fourth, 1900], $this->pickedTry('repeats', $this->anna, $puzzle));

        self::assertSame([$second, 2000], $this->pickedTry('second', $this->anna, $puzzle, period: '12m'));
        self::assertNull($this->pickedTry('second', $this->anna, $puzzle, period: '3m'), 'The 2nd try was longer ago, the 3rd one does not move up');
        self::assertSame([$third, 2100], $this->pickedTry('third', $this->anna, $puzzle, period: '3m'));
    }

    public function testWithoutAMarkedFirstTryNoNumberIsKnown(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $fastest = $this->seedTime($this->anna, $puzzle, 1500, $this->daysAgo(30));
        $this->seedTime($this->anna, $puzzle, 1800, $this->daysAgo(20));

        self::assertNull($this->pickedTry('first', $this->anna, $puzzle));
        self::assertNull($this->pickedTry('second', $this->anna, $puzzle));
        self::assertNull($this->pickedTry('third', $this->anna, $puzzle));
        self::assertSame([$fastest, 1500], $this->pickedTry('repeats', $this->anna, $puzzle));

        // Marked as a first try although an earlier time is there: it is the 1st try, but nothing can be counted from it
        $marked = $this->seedTime($this->ben, $puzzle, 1200, $this->daysAgo(10), firstAttempt: true);
        $earlier = $this->seedTime($this->ben, $puzzle, 1700, $this->daysAgo(15));
        $this->seedTime($this->ben, $puzzle, 1900, $this->daysAgo(5));

        self::assertSame([$marked, 1200], $this->pickedTry('first', $this->ben, $puzzle));
        self::assertNull($this->pickedTry('second', $this->ben, $puzzle));
        self::assertNull($this->pickedTry('third', $this->ben, $puzzle));
        self::assertSame([$earlier, 1700], $this->pickedTry('repeats', $this->ben, $puzzle), 'Never the one marked as a first try');
    }

    public function testTriesOfOneDayCountAsTheyWereAdded(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $day = $this->daysAgo(8);
        $third = $this->seedTime($this->anna, $puzzle, 1700, $day, trackedAt: $day->modify('+3 hours'));
        $this->seedTime($this->anna, $puzzle, 2500, $day, firstAttempt: true, trackedAt: $day->modify('+1 hour'));
        // An old copy, marked as a first try as well
        $second = $this->seedTime($this->anna, $puzzle, 1600, $day, firstAttempt: true, trackedAt: $day->modify('+2 hours'));

        self::assertSame([$second, 1600], $this->pickedTry('second', $this->anna, $puzzle));
        self::assertSame([$third, 1700], $this->pickedTry('third', $this->anna, $puzzle));
        self::assertSame([$second, 1600], $this->pickedTry('repeats', $this->anna, $puzzle));
    }

    public function testATimeWithoutADayOrWithoutATimeInTheNumbers(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $this->seedTime($this->anna, $puzzle, 2400, $this->daysAgo(30), firstAttempt: true);
        $this->seedTime($this->anna, $puzzle, null, $this->daysAgo(25));
        $second = $this->seedTime($this->anna, $puzzle, 2300, $this->daysAgo(400), trackedAt: $this->daysAgo(20), finishedAtIsNull: true);
        $third = $this->seedTime($this->anna, $puzzle, 2200, $this->daysAgo(10));

        self::assertSame([$second, 2300], $this->pickedTry('second', $this->anna, $puzzle), 'Solved without a time is no try here, no day is the day it was added');
        self::assertSame([$third, 2200], $this->pickedTry('third', $this->anna, $puzzle));
    }

    /**
     * A time that waits for verification is shown to nobody else, and it must not show through a gap in the numbers either:
     * without the first try the 2nd one is not called the 2nd, without the one between the next takes its number.
     */
    public function testATimeWaitingForVerificationDoesNotShowThroughTheNumbers(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $this->seedTime($this->anna, $puzzle, 600, $this->daysAgo(30), firstAttempt: true, suspicious: true);
        $repeat = $this->seedTime($this->anna, $puzzle, 1800, $this->daysAgo(20));
        $this->seedTime($this->anna, $puzzle, 1900, $this->daysAgo(10));

        self::assertNull($this->pickedTry('first', $this->anna, $puzzle));
        self::assertNull($this->pickedTry('second', $this->anna, $puzzle));
        self::assertNull($this->pickedTry('third', $this->anna, $puzzle));
        self::assertSame([$repeat, 1800], $this->pickedTry('repeats', $this->anna, $puzzle));

        $this->seedTime($this->ben, $puzzle, 2400, $this->daysAgo(30), firstAttempt: true);
        $this->seedTime($this->ben, $puzzle, 700, $this->daysAgo(20), suspicious: true);
        $next = $this->seedTime($this->ben, $puzzle, 2000, $this->daysAgo(10));

        self::assertSame([$next, 2000], $this->pickedTry('second', $this->ben, $puzzle));
        self::assertNull($this->pickedTry('third', $this->ben, $puzzle));
        self::assertSame([$next, 2000], $this->pickedTry('repeats', $this->ben, $puzzle));
    }

    /**
     * Known only to its month or year, a time may have come before or after another one of it: then no number is given
     */
    public function testAnOrderNobodyKnowsGivesNoNumber(): void
    {
        $day = static fn (string $date): DateTimeImmutable => new DateTimeImmutable($date);

        // The marked first try is the first one, however little is known of its day
        $clear = $this->seedPuzzle(500);
        $this->seedTime($this->anna, $clear, 2400, $day('2025-03-01'), firstAttempt: true, precision: DatePrecision::Month);
        $second = $this->seedTime($this->anna, $clear, 2300, $day('2025-03-01'));
        $third = $this->seedTime($this->anna, $clear, 2200, $day('2025-04-01'), precision: DatePrecision::Month);
        $this->seedTime($this->anna, $clear, 2100, $day('2025-05-01'));
        self::assertSame([$second, 2300], $this->pickedTry('second', $this->anna, $clear));
        self::assertSame([$third, 2200], $this->pickedTry('third', $this->anna, $clear), 'A whole month between two known ones');

        // The 2nd and the 3rd one in the same month, one of them on a day
        $sameMonth = $this->seedPuzzle(500);
        $this->seedTime($this->anna, $sameMonth, 2400, $day('2025-01-10'), firstAttempt: true);
        $this->seedTime($this->anna, $sameMonth, 2300, $day('2025-03-01'), precision: DatePrecision::Month);
        $this->seedTime($this->anna, $sameMonth, 2200, $day('2025-03-20'));
        self::assertNull($this->pickedTry('second', $this->anna, $sameMonth));
        self::assertNull($this->pickedTry('third', $this->anna, $sameMonth));

        // The 3rd and the 4th one in the same year: the 2nd is known, the 3rd is not
        $sameYear = $this->seedPuzzle(500);
        $this->seedTime($this->anna, $sameYear, 2400, $day('2023-01-10'), firstAttempt: true);
        $known = $this->seedTime($this->anna, $sameYear, 2300, $day('2023-05-10'));
        $this->seedTime($this->anna, $sameYear, 2200, $day('2024-01-01'), precision: DatePrecision::Year);
        $fastest = $this->seedTime($this->anna, $sameYear, 2100, $day('2024-06-10'));
        self::assertSame([$known, 2300], $this->pickedTry('second', $this->anna, $sameYear));
        self::assertNull($this->pickedTry('third', $this->anna, $sameYear));
        self::assertSame([$fastest, 2100], $this->pickedTry('repeats', $this->anna, $sameYear), 'The fastest repeat needs no order');

        // A time of the same month as the marked first try, itself not marked, may be the earlier one
        $before = $this->seedPuzzle(500);
        $this->seedTime($this->anna, $before, 2400, $day('2025-03-15'), firstAttempt: true);
        $unmarked = $this->seedTime($this->anna, $before, 2300, $day('2025-03-01'), precision: DatePrecision::Month);
        self::assertNull($this->pickedTry('second', $this->anna, $before));
        self::assertSame([$unmarked, 2300], $this->pickedTry('repeats', $this->anna, $before));
    }

    public function testTriesOfAPairAreCountedForExactlyThatPair(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $annaAndBen = $this->seedTeam([$this->anna, $this->ben]);
        $annaAndCleo = $this->seedTeam([$this->anna, $this->cleo]);
        // Neither a solo time nor one with somebody else is a try of the pair
        $this->seedTime($this->anna, $puzzle, 2000, $this->daysAgo(40), firstAttempt: true);
        $this->seedTime($this->anna, $puzzle, 1500, $this->daysAgo(30), firstAttempt: true, teamId: $annaAndBen);
        $this->seedTime($this->cleo, $puzzle, 1400, $this->daysAgo(25), firstAttempt: true, teamId: $annaAndCleo);
        $second = $this->seedTime($this->ben, $puzzle, 1300, $this->daysAgo(20), teamId: $annaAndBen);

        $rows = $this->query->forSubjects(
            ComparisonKind::Pairs,
            [ComparisonSubjectRef::team($annaAndBen), ComparisonSubjectRef::team($annaAndCleo)],
            ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: true, show: 'all', times: 'second'),
        );

        self::assertSame([$second], array_map(static fn (ComparisonTimeRow $row): string => $row->bestTimeId, $rows));
    }

    public function testPuzzlesToShowCountsOnlyThoseWhoHaveTheTry(): void
    {
        $puzzle = $this->seedPuzzle(500);
        $shared = $this->seedPuzzle(500);

        foreach ([$this->anna, $this->ben] as $player) {
            $this->seedTime($player, $puzzle, 2000, $this->daysAgo(30), firstAttempt: true);
            $this->seedTime($player, $shared, 2000, $this->daysAgo(30), firstAttempt: true);
            $this->seedTime($player, $shared, 1900, $this->daysAgo(20));
        }

        $this->seedTime($this->anna, $puzzle, 1900, $this->daysAgo(20));

        foreach (['second', 'repeats'] as $times) {
            $rows = $this->rows([$this->anna, $this->ben], ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: true, times: $times));
            self::assertEqualsCanonicalizing([$this->key($this->anna, $shared), $this->key($this->ben, $shared)], array_keys($rows), $times);
        }
    }

    public function testNoSubjectsNoQuery(): void
    {
        self::assertSame([], $this->query->forSubjects(ComparisonKind::Teams, [ComparisonSubjectRef::player($this->anna)], ComparisonCriteria::fromUserInput(subjectCount: 1, isMember: false)));
    }

    /**
     * @return null|array{string, int} the time's id and seconds, null = the player has no such try there
     */
    private function pickedTry(string $times, string $playerId, string $puzzleId, null|string $period = null): null|array
    {
        $criteria = ComparisonCriteria::fromUserInput(subjectCount: 1, isMember: true, show: 'all', times: $times, period: $period);
        $row = $this->rows([$playerId], $criteria)[$this->key($playerId, $puzzleId)] ?? null;

        return $row === null ? null : [$row->bestTimeId, $row->bestSeconds];
    }

    /**
     * @param list<string> $playerIds
     * @return array<string, ComparisonTimeRow> keyed by "playerId/puzzleId"
     */
    private function rows(array $playerIds, null|ComparisonCriteria $criteria = null): array
    {
        $criteria ??= ComparisonCriteria::fromUserInput(subjectCount: count($playerIds), isMember: false);
        $rows = $this->query->forSubjects(
            ComparisonKind::Solo,
            array_map(ComparisonSubjectRef::player(...), $playerIds),
            $criteria,
        );

        $keyed = [];

        foreach ($rows as $row) {
            $keyed[$this->key($row->subject->id, $row->puzzleId)] = $row;
        }

        return $keyed;
    }

    /**
     * @param list<string> $playerIds
     * @return list<string>
     */
    private function puzzles(array $playerIds, ComparisonCriteria $criteria): array
    {
        return array_values(array_unique(array_map(
            static fn(ComparisonTimeRow $row): string => $row->puzzleId,
            array_values($this->rows($playerIds, $criteria)),
        )));
    }

    /**
     * @param list<ComparisonTimeRow> $rows
     * @return list<string>
     */
    private static function summary(array $rows): array
    {
        return array_map(
            static fn(ComparisonTimeRow $row): string => implode('/', [$row->subject->toString(), $row->puzzleId, $row->bestSeconds, $row->bestTimeId, $row->attempts]),
            $rows,
        );
    }

    private function key(string $subjectId, string $puzzleId): string
    {
        return $subjectId . '/' . $puzzleId;
    }

    private function daysAgo(int $days): DateTimeImmutable
    {
        return $this->now->setTime(12, 0)->modify("-{$days} days");
    }
}
