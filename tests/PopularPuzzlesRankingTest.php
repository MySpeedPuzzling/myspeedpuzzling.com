<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\PopularEventStrip;
use SpeedPuzzling\Web\Results\PopularPuzzle;
use SpeedPuzzling\Web\Results\PopularPuzzlesList;
use SpeedPuzzling\Web\Results\PopularRankingPayload;
use SpeedPuzzling\Web\Results\PopularStripPuzzle;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Value\PopularChipKind;
use SpeedPuzzling\Web\Value\PopularEventKind;
use SpeedPuzzling\Web\Value\PopularWindow;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The ranking rules of the "popular now" view (docs/features/puzzle-overview/popular-puzzles.md "Ranking rules", "Why
 * chip", "Strips"), on seeded rows only - every fixture result is taken out of the windows first.
 */
final class PopularPuzzlesRankingTest extends KernelTestCase
{
    use PopularPuzzlesSeeding;

    private PopularPuzzles $popular;

    /** @var list<string> */
    private array $players;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->popular = self::getContainer()->get(PopularPuzzles::class);

        self::quietFixtures();
        self::clearPopularCache();
        $this->players = self::seedPopularPlayers(20);
    }

    protected function tearDown(): void
    {
        self::clearPopularCache();
        parent::tearDown();
    }

    public function testAPuzzleScoresItsDistinctPlayersAndTheirResultsBreakTies(): void
    {
        $repeated = self::seedPopularPuzzle('Three Players Twice');
        self::seedPopularResults($repeated, $this->players(3));
        self::seedPopularResults($repeated, $this->players(3), trackedAgo: '-1 day', finishedAgo: '-1 day');

        $wider = self::seedPopularPuzzle('Four Players Once');
        self::seedPopularResults($wider, $this->players(4));

        $sameAsRepeated = self::seedPopularPuzzle('Three Players Once');
        self::seedPopularResults($sameAsRepeated, $this->players(3));

        $week = $this->week();

        self::assertSame([$wider, $repeated, $sameAsRepeated], $this->idsOf($week->entries), 'Players first, then results.');
        self::assertSame(3, $this->entry($week, $repeated)->players);
        self::assertSame(6, $this->entry($week, $repeated)->results);
    }

    public function testEqualPuzzlesAreInPuzzleIdOrder(): void
    {
        $first = self::seedPopularPuzzle('Twin A');
        $second = self::seedPopularPuzzle('Twin B');
        self::seedPopularResults($second, $this->players(3));
        self::seedPopularResults($first, $this->players(3));

        $expected = [$first, $second];
        sort($expected);

        self::assertSame($expected, $this->idsOf($this->week()->entries));
    }

    public function testAnImportedResultWithoutAPlayerCountsAsOne(): void
    {
        $puzzleId = self::seedPopularPuzzle('Imported Evening');
        self::seedPopularResults($puzzleId, [$this->players[0], null, null]);

        self::assertSame(3, $this->entry($this->week(), $puzzleId)->players);
    }

    public function testFewerThanThreePlayersAreNotRanked(): void
    {
        $puzzleId = self::seedPopularPuzzle('Only Two');
        self::seedPopularResults($puzzleId, $this->players(2));
        self::seedPopularResults($puzzleId, $this->players(2), trackedAgo: '-1 day', finishedAgo: '-1 day');

        self::assertNull($this->entryOrNull($this->week(), $puzzleId));
    }

    public function testSuspiciousAndUnfinishedResultsAreNotCounted(): void
    {
        $puzzleId = self::seedPopularPuzzle('Doubtful Night');
        self::seedPopularResults($puzzleId, $this->players(2));
        self::seedPopularResults($puzzleId, [$this->players[5]], suspicious: true);
        self::seedPopularResults($puzzleId, [$this->players[6]], piecesPlaced: 400);

        self::assertNull($this->entryOrNull($this->week(), $puzzleId), 'A suspicious and an unfinished result made it three.');

        self::seedPopularResults($puzzleId, [$this->players[7]]);
        self::clearPopularCache();
        self::assertSame(3, $this->entry($this->week(), $puzzleId)->players);
    }

    /**
     * A result counts when entered AND solved in the window - a late entry of an old solve does not make a puzzle popular
     * now. A finish date entered as a day (midnight) on the window's first day still counts.
     */
    public function testALateEntryOfAnOldSolveCountsOnlyWhereItWasSolved(): void
    {
        $late = self::seedPopularPuzzle('Old Solve Entered Now');
        self::seedPopularResults($late, $this->players(3), trackedAgo: '-1 day', finishedAgo: '-20 days');

        $dayOnly = self::seedPopularPuzzle('Finished On The First Day');
        self::seedPopularResults($dayOnly, $this->players(3), trackedAgo: '-1 day', finishedAgo: '-7 days midnight');

        $noFinish = self::seedPopularPuzzle('No Finish Date');
        self::seedPopularResults($noFinish, $this->players(3), trackedAgo: '-3 days', finishedAgo: null);

        $enteredBefore = self::seedPopularPuzzle('Entered Before The Week');
        self::seedPopularResults($enteredBefore, $this->players(3), trackedAgo: '-8 days', finishedAgo: '-8 days');

        $week = $this->week();
        self::assertNull($this->entryOrNull($week, $late));
        self::assertNull($this->entryOrNull($week, $enteredBefore));
        self::assertNotNull($this->entryOrNull($week, $dayOnly));
        self::assertNotNull($this->entryOrNull($week, $noFinish));

        $month = $this->popular->list(PopularWindow::Month);
        self::assertNotNull($this->entryOrNull($month, $late), 'Solved 20 days ago - in the month.');
        self::assertNotNull($this->entryOrNull($month, $enteredBefore));
    }

    /**
     * A result known only to its month or year (an imported spreadsheet row stands on the first day of the period) is not
     * known to be solved in the window (docs/features/data-import/date-precision.md)
     */
    public function testAResultWithoutARealDayIsNotCounted(): void
    {
        $puzzleId = self::seedPopularPuzzle('Imported December');
        self::seedPopularResults($puzzleId, $this->players(3), trackedAgo: '-1 day', finishedAgo: '-3 days');
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle_solving_time SET finished_at_precision = 'month' WHERE puzzle_id = :id",
            ['id' => $puzzleId],
        );

        self::assertNull($this->entryOrNull($this->week(), $puzzleId));
        self::assertNull($this->entryOrNull($this->popular->list(PopularWindow::Month), $puzzleId));
    }

    public function testTheEventChipNeedsFivePlayersAndAThirdOfThePuzzlesPlayers(): void
    {
        $eventId = self::seedPopularEvent('Willow Creek Puzzle Cup');

        // 15 players, 5 through the event: exactly a third
        $third = self::seedPopularPuzzle('Exactly A Third');
        self::seedPopularResults($third, array_slice($this->players, 0, 5), competitionId: $eventId);
        self::seedPopularResults($third, array_slice($this->players, 5, 10));

        // 16 players, 5 through the event: less than a third
        $less = self::seedPopularPuzzle('Less Than A Third');
        self::seedPopularResults($less, array_slice($this->players, 0, 5), competitionId: $eventId);
        self::seedPopularResults($less, array_slice($this->players, 5, 11));

        // 4 players, all through the event: fewer than 5
        $few = self::seedPopularPuzzle('Four At The Event');
        self::seedPopularResults($few, $this->players(4), competitionId: $eventId);

        $week = $this->week();
        $chip = $this->entry($week, $third)->chip;
        self::assertSame(PopularChipKind::Event, $chip?->kind);
        self::assertSame('Willow Creek Puzzle Cup', $chip->event?->name);
        self::assertSame(PopularEventKind::Competition, $chip->event->kind);
        self::assertSame($eventId, $chip->event->id);

        // Not the event - the next chip (trending: 16 players, nobody before)
        self::assertSame(PopularChipKind::NewThisWeek, $this->entry($week, $less)->chip?->kind);
        self::assertNull($this->entry($week, $few)->chip);
    }

    public function testTrendingNeedsTenPlayersAndThreeTimesTheWeeklyAverageBefore(): void
    {
        // 10 now, nobody before: "New this week"
        $fresh = self::seedPopularPuzzle('Fresh Arrival');
        self::seedPopularResults($fresh, $this->players(10));

        // 10 now, 9 in the 4 weeks before: 10 / ((9 + 4) / 4) = 3.08
        $trending = self::seedPopularPuzzle('Trending Star');
        self::seedPopularResults($trending, $this->players(10));
        self::seedPopularResults($trending, array_slice($this->players, 10, 9), trackedAgo: '-20 days', finishedAgo: '-20 days');

        // 10 now, 10 before: 10 / 3.5 = 2.86
        $steady = self::seedPopularPuzzle('Steady Favourite');
        self::seedPopularResults($steady, $this->players(10));
        self::seedPopularResults($steady, array_slice($this->players, 10, 10), trackedAgo: '-20 days', finishedAgo: '-20 days');

        // 9 now, nobody before
        $small = self::seedPopularPuzzle('Small Crowd');
        self::seedPopularResults($small, $this->players(9));

        $week = $this->week();
        self::assertSame(PopularChipKind::NewThisWeek, $this->entry($week, $fresh)->chip?->kind);
        self::assertSame(PopularChipKind::Trending, $this->entry($week, $trending)->chip?->kind);
        self::assertNull($this->entry($week, $steady)->chip);
        self::assertNull($this->entry($week, $small)->chip);

        // The month knows no trending
        $month = $this->popular->list(PopularWindow::Month);
        self::assertNull($this->entry($month, $fresh)->chip);
    }

    public function testTheNewChipIsAPuzzleApprovedInsideTheWindowAndAnEventBeatsIt(): void
    {
        $thisWeek = self::seedPopularPuzzle('Approved Three Days Ago', approvedAgo: '-3 days');
        self::seedPopularResults($thisWeek, $this->players(3));

        $thisMonth = self::seedPopularPuzzle('Approved Twenty Days Ago', approvedAgo: '-20 days');
        self::seedPopularResults($thisMonth, $this->players(3));

        $eventId = self::seedPopularEvent('Birch Hall Open');
        $both = self::seedPopularPuzzle('New And At An Event', approvedAgo: '-3 days');
        self::seedPopularResults($both, $this->players(12), competitionId: $eventId);

        $week = $this->week();
        self::assertSame(PopularChipKind::New, $this->entry($week, $thisWeek)->chip?->kind);
        self::assertNull($this->entry($week, $thisMonth)->chip);
        self::assertSame(PopularChipKind::Event, $this->entry($week, $both)->chip?->kind, 'event > trending > new');

        $month = $this->popular->list(PopularWindow::Month);
        self::assertSame(PopularChipKind::New, $this->entry($month, $thisMonth)->chip?->kind);
    }

    public function testTrendingCollapsesIdenticalPuzzlesOfOneBrand(): void
    {
        $calendars = [];
        for ($i = 0; $i < 3; $i++) {
            $calendars[] = self::seedPopularPuzzle('Advent Calendar Village');
        }
        $otherBrand = self::seedPopularPuzzle('Advent Calendar Village', manufacturerId: ManufacturerFixture::MANUFACTURER_TREFL);
        $others = [self::seedPopularPuzzle('Trending Lake'), self::seedPopularPuzzle('Trending Hill')];

        foreach ([...$calendars, $otherBrand, ...$others] as $puzzleId) {
            self::seedPopularResults($puzzleId, $this->players(10));
        }

        $trending = $this->idsOfCards($this->popular->strips()->trending);

        self::assertCount(1, array_intersect($calendars, $trending), 'One card for the identical calendars.');
        self::assertContains($otherBrand, $trending);
        self::assertCount(4, $trending);
    }

    public function testTrendingWithFewerThanFourCardsIsEmpty(): void
    {
        foreach (range(1, 3) as $i) {
            self::seedPopularResults(self::seedPopularPuzzle("Trending {$i}"), $this->players(10));
        }

        self::assertSame([], $this->popular->strips()->trending);

        self::seedPopularResults(self::seedPopularPuzzle('Trending 4'), $this->players(10));
        self::clearPopularCache();

        self::assertCount(4, $this->popular->strips()->trending);
    }

    public function testTrendingSkipsTheDefaultViewsFirstRowsInEveryWindow(): void
    {
        $players = [...$this->players, ...self::seedPopularPlayers(20)];

        // This week: 14 puzzles, all trending (nobody before), puzzle $i by 24 - $i players - the week ranks them 1..14
        $week = [];
        foreach (range(1, 14) as $i) {
            $week[] = $puzzleId = self::seedPopularPuzzle(sprintf('Trending Week %02d', $i));
            self::seedPopularResults($puzzleId, array_slice($players, 0, 24 - $i));
        }

        // The month's first 10 rows: 10 puzzles of 15 days ago with 30 players each (not trending)
        foreach (range(1, 10) as $i) {
            self::seedPopularResults(self::seedPopularPuzzle("Month Crowd {$i}"), array_slice($players, 0, 30), trackedAgo: '-15 days', finishedAgo: '-15 days');
        }

        $afterTheFirstRows = array_slice($week, PopularPuzzles::FIRST_ROWS);

        $default = $this->popular->view();
        self::assertSame(PopularWindow::Week, $default->window);
        self::assertSame($afterTheFirstRows, $this->idsOfCards($default->strips->trending), 'Not the week\'s first 10 rows.');

        // The strips are the same in every window (a switch keeps them): still the default view's first rows skipped
        $month = $this->popular->view(PopularWindow::Month);
        self::assertNotContains($week[0], $this->idsOf($month->list?->slice(0, PopularPuzzles::FIRST_ROWS) ?? []));
        self::assertSame($afterTheFirstRows, $this->idsOfCards($month->strips->trending));
        self::assertSame($afterTheFirstRows, $this->idsOfCards($this->popular->view(PopularWindow::AllTime)->strips->trending));

        // With nothing to skip, the first 12 by lift
        self::assertSame(array_slice($week, 0, PopularPuzzles::STRIP_SIZE), $this->idsOfCards($this->popular->strips()->trending));
    }

    public function testAtEventsThisWeekCountsAnEventsPlayersAndListsItsPuzzles(): void
    {
        $eventId = self::seedPopularEvent('Pine Valley Jigsaw Day');
        $puzzles = [];
        foreach (range(1, 5) as $i) {
            $puzzles[] = $puzzleId = self::seedPopularPuzzle("Pine Valley {$i}");
            self::seedPopularResults($puzzleId, array_slice($this->players, 0, 10 - $i), competitionId: $eventId);
        }

        $smallEventId = self::seedPopularEvent('Tiny Library Meetup');
        self::seedPopularResults(self::seedPopularPuzzle('Tiny Library'), $this->players(4), competitionId: $smallEventId);

        $events = $this->popular->strips()->eventsThisWeek;

        self::assertCount(1, $events, 'An event needs 5 players.');
        self::assertSame('Pine Valley Jigsaw Day', $events[0]->event->name);
        self::assertSame(9, $events[0]->players);
        self::assertSame(array_slice($puzzles, 0, PopularPuzzles::EVENT_PUZZLES_SHOWN), $this->idsOfCards($events[0]->puzzles), 'Its first 3 puzzles by players.');
    }

    public function testAPastEventLoggedThisWeekIsNotAtEventsThisWeekNorAChip(): void
    {
        // A championship of last year, backfilled now by six new players who left the solve date at today
        $eventId = self::seedPopularEvent('Old Mill Championship', day: '-400 days');
        $puzzleId = self::seedPopularPuzzle('Old Mill Waterwheel');
        self::seedPopularResults($puzzleId, $this->players(6), competitionId: $eventId);

        self::assertSame([], $this->popular->strips()->eventsThisWeek);
        self::assertNotSame(PopularChipKind::Event, $this->entry($this->week(), $puzzleId)->chip?->kind);
    }

    public function testAnEventCountsWhenItsDaysTouchTheWindowWithADaySpare(): void
    {
        $edge = self::seedPopularEvent('Edge Day Open', day: '-8 days');
        self::seedPopularResults(self::seedPopularPuzzle('Edge Day'), $this->players(6), competitionId: $edge);

        $before = self::seedPopularEvent('Day Before Edge Open', day: '-9 days');
        self::seedPopularResults(self::seedPopularPuzzle('Day Before Edge'), $this->players(6), competitionId: $before);

        self::assertSame(['Edge Day Open'], $this->eventNames(), 'The window\'s first day minus one still counts, the day before not.');
    }

    public function testAnUndatedEventIsDatedByItsRounds(): void
    {
        $thisWeek = self::seedPopularEvent('Lantern Hall Sprint', day: null);
        $puzzleId = self::seedPopularPuzzle('Lantern Hall');
        self::seedPopularRoundPuzzle($thisWeek, $puzzleId, '-1 day');
        self::seedPopularResults($puzzleId, $this->players(6), competitionId: $thisWeek);

        $lastMonth = self::seedPopularEvent('Copper Bell Sprint', day: null);
        $oldPuzzleId = self::seedPopularPuzzle('Copper Bell');
        self::seedPopularRoundPuzzle($lastMonth, $oldPuzzleId, '-30 days');
        self::seedPopularResults($oldPuzzleId, $this->players(6), competitionId: $lastMonth);

        self::assertSame(['Lantern Hall Sprint'], $this->eventNames());
    }

    public function testAnUndatedEventShowsOnlyThePuzzlesItUsedThisWeek(): void
    {
        $eventId = self::seedPopularEvent('Riverside Virtual Events', day: null);

        $new = self::seedPopularPuzzle('Riverside December');
        self::seedPopularResults($new, $this->players(6), competitionId: $eventId);

        // Used by the event weeks ago - two late entries this week are not this week's
        $old = self::seedPopularPuzzle('Riverside October');
        self::seedPopularResults($old, array_slice($this->players, 10, 5), trackedAgo: '-50 days', finishedAgo: '-50 days', competitionId: $eventId);
        self::seedPopularResults($old, array_slice($this->players, 15, 2), competitionId: $eventId);

        $events = $this->popular->strips()->eventsThisWeek;

        self::assertCount(1, $events);
        self::assertSame([$new], $this->idsOfCards($events[0]->puzzles));
        self::assertSame(6, $events[0]->players, 'Only the puzzles shown count.');
    }

    public function testASeriesLevelPickShowsOnlyThePuzzlesTheSeriesUsedThisWeek(): void
    {
        $seriesId = self::seedPopularSeries('Starlight Weekly Jam');

        $new = self::seedPopularPuzzle('Starlight This Week');
        self::seedPopularResults($new, $this->players(5), seriesId: $seriesId);

        $old = self::seedPopularPuzzle('Starlight Last Month');
        self::seedPopularResults($old, array_slice($this->players, 10, 6), trackedAgo: '-35 days', finishedAgo: '-35 days', seriesId: $seriesId);
        self::seedPopularResults($old, array_slice($this->players, 16, 3), seriesId: $seriesId);

        $events = $this->popular->strips()->eventsThisWeek;

        self::assertCount(1, $events);
        self::assertSame(PopularEventKind::Series, $events[0]->event->kind);
        self::assertSame([$new], $this->idsOfCards($events[0]->puzzles));
    }

    public function testTheUndatedRuleComparesPlayersOfUndatedRowsOnly(): void
    {
        $seriesId = self::seedPopularSeries('Copperleaf Weekly');
        $lastMonth = self::seedPopularEvent('Copperleaf #7', day: '-35 days', seriesId: $seriesId);

        // Used by a dated edition last month (judged by its own days) and picked at the series level by 3 this week
        $again = self::seedPopularPuzzle('Copperleaf Again');
        self::seedPopularResults($again, array_slice($this->players, 10, 6), trackedAgo: '-35 days', finishedAgo: '-35 days', competitionId: $lastMonth);
        self::seedPopularResults($again, $this->players(3), seriesId: $seriesId);

        // 2 earlier players against 2 players this week, one of them logging it twice (3 results): players, not results
        $twice = self::seedPopularPuzzle('Copperleaf Twice');
        self::seedPopularResults($twice, array_slice($this->players, 16, 2), trackedAgo: '-35 days', finishedAgo: '-35 days', seriesId: $seriesId);
        self::seedPopularResults($twice, array_slice($this->players, 3, 2), seriesId: $seriesId);
        self::seedPopularResults($twice, array_slice($this->players, 3, 1), trackedAgo: '-1 day', finishedAgo: '-1 day', seriesId: $seriesId);

        self::seedPopularResults(self::seedPopularPuzzle('Copperleaf New'), $this->players(5), seriesId: $seriesId);

        $events = $this->popular->strips()->eventsThisWeek;

        self::assertCount(1, $events);
        self::assertContains($again, $this->idsOfCards($events[0]->puzzles), 'A dated edition\'s results of last month do not outvote this week\'s series-level players.');
        self::assertNotContains($twice, $this->idsOfCards($events[0]->puzzles), 'A player logging it twice is one player: 2 this week do not outnumber 2 before.');
    }

    public function testAPuzzleNeedsTwoPlayersAtTheEvent(): void
    {
        $eventId = self::seedPopularEvent('Maple Square Open');
        $main = self::seedPopularPuzzle('Maple Square');
        self::seedPopularResults($main, $this->players(5), competitionId: $eventId);

        $stray = self::seedPopularPuzzle('Maple Stray');
        self::seedPopularResults($stray, array_slice($this->players, 10, 1), competitionId: $eventId);

        $pair = self::seedPopularPuzzle('Maple Pair');
        self::seedPopularResults($pair, array_slice($this->players, 11, 2), competitionId: $eventId);

        $events = $this->popular->strips()->eventsThisWeek;

        self::assertCount(1, $events);
        self::assertSame([$main, $pair], $this->idsOfCards($events[0]->puzzles));
        self::assertSame(7, $events[0]->players, 'The stray result counts nowhere.');
    }

    public function testARowMovesAgainstThePreviousWindowOfTheSameLength(): void
    {
        // This week: Riser 5, Faller 4, Newcomer 3. The week before: Faller 8, Riser 3 (the 7 days before this week)
        $riser = self::seedPopularPuzzle('Riser');
        self::seedPopularResults($riser, $this->players(5));
        self::seedPopularResults($riser, $this->players(3), trackedAgo: '-10 days', finishedAgo: '-10 days');

        $faller = self::seedPopularPuzzle('Faller');
        self::seedPopularResults($faller, $this->players(4));
        self::seedPopularResults($faller, $this->players(8), trackedAgo: '-10 days', finishedAgo: '-10 days');

        $newcomer = self::seedPopularPuzzle('Newcomer');
        self::seedPopularResults($newcomer, $this->players(3));

        // Only in the week before - outside this week's list, never named by its payload
        $gone = self::seedPopularPuzzle('Gone Quiet');
        self::seedPopularResults($gone, $this->players(6), trackedAgo: '-10 days', finishedAgo: '-10 days');

        $week = $this->week();
        self::assertSame([$riser, $faller, $newcomer], $this->idsOf($week->entries));
        self::assertSame([1, 2, 3], array_map(static fn (PopularPuzzle $entry): int => $entry->rank, $week->entries));

        // The week before: Faller 1, Gone Quiet 2, Riser 3
        self::assertSame(2, $this->entry($week, $riser)->move?->placesGained);
        self::assertSame(-1, $this->entry($week, $faller)->move?->placesGained);
        self::assertTrue($this->entry($week, $newcomer)->move?->isNew);
        self::assertSame(PopularWindow::Week, $this->entry($week, $riser)->move?->window);

        $cached = self::getContainer()->get('popular_puzzles_cache')->getItem(PopularPuzzles::KEY_WEEK)->get();
        self::assertInstanceOf(PopularRankingPayload::class, $cached);
        self::assertArrayNotHasKey($gone, $cached->previousRanks, 'The payload names only its own rows.');

        // The month against the 30 days before it: nobody then - every row is new
        $month = $this->popular->list(PopularWindow::Month);
        $move = $this->entry($month, $faller)->move;
        self::assertNotNull($move);
        self::assertTrue($move->isNew);
        self::assertSame(PopularWindow::Month, $move->window);
    }

    public function testATrendingCardKnowsItsUsualWeek(): void
    {
        $players = [...$this->players, ...self::seedPopularPlayers(10)];

        // The week's first 10 rows (Trending skips them)
        foreach (range(1, PopularPuzzles::FIRST_ROWS) as $i) {
            self::seedPopularResults(self::seedPopularPuzzle("Crowd {$i}"), array_slice($players, 0, 30));
        }

        // 12 now each; in the 4 weeks before: nobody, 8 (usually 2 a week), 2 (under 1 a week)
        $fresh = self::seedPopularPuzzle('Fresh Tile');
        self::seedPopularResults($fresh, array_slice($players, 0, 12));
        $usual = self::seedPopularPuzzle('Usual Tile');
        self::seedPopularResults($usual, array_slice($players, 0, 12));
        self::seedPopularResults($usual, array_slice($players, 12, 8), trackedAgo: '-20 days', finishedAgo: '-20 days');
        $rare = self::seedPopularPuzzle('Rare Tile');
        self::seedPopularResults($rare, array_slice($players, 0, 12));
        self::seedPopularResults($rare, array_slice($players, 12, 2), trackedAgo: '-20 days', finishedAgo: '-20 days');
        self::seedPopularResults(self::seedPopularPuzzle('Fourth Tile'), array_slice($players, 0, 12));

        $cards = [];
        foreach ($this->popular->view()->strips->trending as $card) {
            $cards[$card->puzzle->puzzleId] = $card;
        }

        self::assertSame(PopularChipKind::NewThisWeek, $cards[$fresh]->trending ?? null);
        self::assertSame(0, $cards[$fresh]->before);
        self::assertSame(PopularChipKind::Trending, $cards[$usual]->trending ?? null);
        self::assertSame(8, $cards[$usual]->before);
        self::assertSame(2, $cards[$usual]->usualWeek());
        self::assertSame(2, $cards[$rare]->before ?? null);
        self::assertSame(0, $cards[$rare]->usualWeek(), 'Under one a week.');
    }

    public function testTheEventsCardCarriesItsLogoPlaceAndDay(): void
    {
        $eventId = self::seedPopularEvent('Harbour Lights Open');
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition SET location = 'Brno', logo = 'competitions/harbour.png', is_online = false WHERE id = :id",
            ['id' => $eventId],
        );
        self::seedPopularResults(self::seedPopularPuzzle('Harbour Lights'), $this->players(6), competitionId: $eventId);

        $event = $this->popular->strips()->eventsThisWeek[0]->event ?? null;

        self::assertNotNull($event);
        self::assertSame('Brno', $event->location);
        self::assertSame('competitions/harbour.png', $event->logo);
        self::assertFalse($event->isOnline);
        self::assertSame(TestClock::now()->modify('-2 days')->format('Y-m-d'), $event->dateFrom?->format('Y-m-d'));
        self::assertSame('HO', $event->initials());
    }

    public function testTheDefaultViewFallsBackFromAThinWeekToTheMonthAndToAllTime(): void
    {
        // 9 ranked this week, 10 this month
        foreach (range(1, 9) as $i) {
            self::seedPopularResults(self::seedPopularPuzzle("Weekly {$i}"), $this->players(3));
        }
        self::seedPopularResults(self::seedPopularPuzzle('Monthly'), $this->players(3), trackedAgo: '-20 days', finishedAgo: '-20 days');

        $view = $this->popular->view();
        self::assertSame(PopularWindow::Month, $view->window);
        self::assertFalse($view->chosen);
        self::assertSame(10, $view->list?->count());

        // A picked window shows what it has
        $week = $this->popular->view(PopularWindow::Week);
        self::assertSame(PopularWindow::Week, $week->window);
        self::assertTrue($week->chosen);
        self::assertSame(9, $week->list?->count());

        self::assertNull($this->popular->view(PopularWindow::AllTime)->list);

        // One more this week: the week is shown
        self::seedPopularResults(self::seedPopularPuzzle('Weekly 10'), $this->players(3));
        self::clearPopularCache();
        self::assertSame(PopularWindow::Week, $this->popular->view()->window);
    }

    public function testTheDefaultViewFallsBackToAllTimeWhenTheMonthIsThinToo(): void
    {
        foreach (range(1, 9) as $i) {
            self::seedPopularResults(self::seedPopularPuzzle("Monthly {$i}"), $this->players(3), trackedAgo: '-20 days', finishedAgo: '-20 days');
        }

        $view = $this->popular->view();
        self::assertSame(PopularWindow::AllTime, $view->window);
        self::assertNull($view->list);
        self::assertSame([], $this->popular->view(PopularWindow::Week)->list?->entries);
    }

    public function testTheListCarriesWhatTheRowsRender(): void
    {
        $puzzleId = self::seedPopularPuzzle('Rendered Row');
        self::seedPopularResults($puzzleId, $this->players(3));

        $week = $this->week();
        $entry = $this->entry($week, $puzzleId);

        self::assertSame('Rendered Row', $entry->puzzle->puzzleName);
        self::assertSame(PopularWindow::Week, $week->window);
        self::assertEquals(TestClock::now(), $week->computedAt);
    }

    private function week(): PopularPuzzlesList
    {
        return $this->popular->list(PopularWindow::Week);
    }

    /**
     * @return list<string>
     */
    private function players(int $count): array
    {
        return array_slice($this->players, 0, $count);
    }

    private function entry(PopularPuzzlesList $list, string $puzzleId): PopularPuzzle
    {
        $entry = $this->entryOrNull($list, $puzzleId);
        self::assertNotNull($entry, "{$puzzleId} is not ranked.");

        return $entry;
    }

    private function entryOrNull(PopularPuzzlesList $list, string $puzzleId): null|PopularPuzzle
    {
        foreach ($list->entries as $entry) {
            if ($entry->puzzle->puzzleId === $puzzleId) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param list<PopularPuzzle> $entries
     * @return list<string>
     */
    private function idsOf(array $entries): array
    {
        return array_map(static fn (PopularPuzzle $entry): string => $entry->puzzle->puzzleId, $entries);
    }

    /**
     * @return list<string>
     */
    private function eventNames(): array
    {
        return array_map(static fn (PopularEventStrip $strip): string => $strip->event->name, $this->popular->strips()->eventsThisWeek);
    }

    /**
     * @param list<PopularStripPuzzle> $cards
     * @return list<string>
     */
    private function idsOfCards(array $cards): array
    {
        return array_map(static fn (PopularStripPuzzle $card): string => $card->puzzle->puzzleId, $cards);
    }
}
