<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueViewPerson;
use SpeedPuzzling\Web\Services\Leagues\LeaguePublicTablesBuilder;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesResolver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * The table part of a public league (templates/league/_tables.html.twig, README "The table part, polished") at a size the
 * fixtures do not have: a made-up club championship of 12 rounds, players moving between three divisions, points per
 * division, best 10, an overall table - computed by the real calculator, rendered without a database.
 *
 *   ana   one, every round           cid   one, rounds 3 and 7 missed (both dropped)
 *   ben   one until round 6, then two (6 + 6 = a tie, his division now: two)
 *   dee   two, rounds 1, 2 and 3 missed (two dropped, one counts)      eve   three; listed in one but never played there
 */
final class LeagueTablePartTest extends KernelTestCase
{
    private const string ANA = '018d0000-0000-0000-0000-0000000000a1';
    private const string BEN = '018d0000-0000-0000-0000-0000000000b1';

    public function testAMissedRoundIsADashAndOnlyARealResultIsAStruckNumber(): void
    {
        $two = self::render(self::championship())->filter('#league-division-2');
        $dee = self::row($two, 'Dee Stone');
        $cells = $dee->filter('td.lg-col-week');

        // Two missed rounds are dropped, the third one counts as 0 - every one a dash, never a (struck) 0
        self::assertCount(3, $dee->filter('[data-league-missed]'));
        self::assertCount(2, $dee->filter('[data-league-missed].lg-struck[data-league-dropped]'));
        self::assertStringNotContainsString('0', implode('', $cells->slice(0, 3)->each(static fn (Crawler $cell): string => $cell->text())));
        self::assertStringContainsString('No result this round', $cells->eq(0)->text(), 'a screen reader hears what the dash is');

        // Ana played all 12: her two weakest results are struck numbers, said as such
        $struck = self::row(self::render(self::championship())->filter('#league-division-1'), 'Ana Hill')->filter('[data-league-dropped]');
        self::assertCount(2, $struck);
        self::assertCount(0, $struck->filter('[data-league-missed]'));
        self::assertMatchesRegularExpression('/^\d+ \(does not count\)$/', $struck->first()->text());

        // One key line for the dash, the struck number with its own
        self::assertSame(['played_elsewhere', 'dropped', 'missed'], array_slice(self::legend($two), 0, 3), 'a division tab explains "played elsewhere" first');
    }

    public function testTheOverallSaysTheUsualDivisionOnceAndMarksOnlyTheOthers(): void
    {
        $overall = self::render(self::championship())->filter('#league-division-overall');

        self::assertSame('L1', $overall->filter('[data-league-grid] [data-league-row]')->first()->filter('[data-league-usual-division] [aria-hidden]')->text());
        self::assertCount(0, self::row($overall, 'Ana Hill')->filter('[data-league-division-mark]'));

        // Ben's values come half and half: his division now (two) is the usual one, the six from one are marked
        $ben = self::row($overall, 'Ben Frost');
        self::assertSame('(Liga 2)', $ben->filter('[data-league-usual-division] .visually-hidden')->text());
        self::assertSame(['one'], array_values(array_unique($ben->filter('[data-league-division-mark]')->each(static fn (Crawler $mark): string => (string) $mark->attr('data-league-division-mark')))));
        self::assertCount(6, $ben->filter('[data-league-division-mark]'));
        self::assertContains('overall_mark', self::legend($overall));
        self::assertContains('usual', self::legend($overall));

        // In the division tables the rounds played elsewhere are a pill, not a value
        $elsewhere = self::row(self::render(self::championship())->filter('#league-division-2'), 'Ben Frost')->filter('[data-league-elsewhere]');
        self::assertCount(6, $elsewhere);
        self::assertSame('in L1', $elsewhere->first()->filter('[aria-hidden]')->text());
    }

    public function testWhoNeverPlayedInADivisionIsFoldedAwayAndNotCounted(): void
    {
        $page = self::render(self::championship());
        $one = $page->filter('#league-division-1');
        self::assertNotContains('Eve Marsh', $one->filter('[data-league-grid] [data-league-team]')->each(static fn (Crawler $name): string => $name->text()));
        self::assertNotContains('Eve Marsh', $one->filter('[data-league-phone-rows] [data-league-team]')->each(static fn (Crawler $name): string => $name->text()));
        self::assertSame('Not ranked: 1 player who never played in this division', $one->filter('[data-league-folded] summary')->text());
        self::assertSame(['Eve Marsh'], $one->filter('[data-league-folded-row]')->each(static fn (Crawler $row): string => $row->text()));
        self::assertNull($one->filter('[data-league-folded]')->attr('open'));
        self::assertNotContains('no_place', self::legend($one), 'never "no round played yet" for them');

        // The count says what it counts
        $count = $page->filter('[data-league-tab-count]')->eq(1);
        self::assertSame(['3', '3 players played here'], [$count->text(), $count->attr('title')]);
        self::assertSame('Division: Liga 1, 3 players played here', $page->filter('#league-division-tab-1')->attr('aria-label'), 'a screen reader hears the count with the tab');

        // Before the first round counts nobody could have played: everybody listed, in every locale also for nobody
        $empty = self::render(self::championship(0)->division('four', 'Liga 4', 'L4'), 'cs');
        self::assertSame('0 hráčů', $empty->filter('[data-league-tab-count]')->last()->attr('title'));
        self::assertCount(0, $empty->filter('[data-league-folded]'));
        $nobody = self::render(self::championship()->division('four', 'Liga 4', 'L4'), 'cs');
        self::assertSame('0 hráčů tu hrálo', $nobody->filter('[data-league-tab-count]')->last()->attr('title'));

        // While the season runs
        $running = self::render(self::championship(8))->filter('#league-division-1');
        self::assertSame('Also listed: 1 player who never played here', $running->filter('[data-league-folded] summary')->text());
    }

    public function testAPhoneRowTellsTheTotalAndUnfoldsTheSeasonAsAList(): void
    {
        $long = self::render(self::championship(8))->filter('#league-division-overall');
        $row = self::phoneRow($long, 'Ana Hill');
        self::assertNull($row->filter('details[data-league-row-fold]')->attr('open'));
        // The line: place, name, her division, the rounds played, the latest counted one by its name, the total - no link a tap could hit
        self::assertSame('1 Ana Hill L1(Liga 1) 8 of 8 rounds played Round 8: 50 Total: 400', $row->filter('summary')->text());
        self::assertCount(0, $row->filter('summary a'));
        // Opened: a line per round with a result - its name, day, division, value - then the profile, nothing is behind a first place
        self::assertSame(range(1, 8), self::rounds($row));
        self::assertSame('Round 1 · 6 Jun L1(Liga 1) 50', $row->filter('[data-league-row-list] > li')->first()->text());
        self::assertCount(0, $row->filter('[data-league-row-missed], [data-league-row-behind]'));
        self::assertSame('View profile', $row->filter('.lg-row-more > :last-child')->text());

        // Cid missed rounds 3 and 7: one line at the end of the list; a missed latest round is not told in the closed line
        $cid = self::phoneRow($long, 'Cid Vale');
        self::assertSame([1, 2, 4, 5, 6, 8], self::rounds($cid));
        self::assertSame('Missed: 2 rounds', $cid->filter('[data-league-row-missed]')->text());
        self::assertCount(0, self::phoneRow(self::render(self::championship(7))->filter('#league-division-overall'), 'Cid Vale')->filter('[data-league-row-latest]'));
        self::assertMatchesRegularExpression('/^\d+ points behind first place$/', $cid->filter('[data-league-row-behind]')->text());

        // A short season is told the same way, and without marks there is no column for them
        $short = self::render(self::championship(4, 6, rules: ['overall' => ['key' => 'all_results', 'params' => ['marks' => false]]]))->filter('#league-division-overall');
        self::assertCount(0, $short->filter('[data-league-phone-rows] .lg-row-item-mark'));
        self::assertSame(range(1, 4), self::rounds(self::phoneRow($short, 'Ana Hill')));

        // The wide grid opens at the latest counted round
        self::assertSame('8', $long->filter('[data-league-grid]')->attr('data-league-latest'));
        self::assertStringNotContainsString('lg-grid-wrap--long', (string) $long->filter('[data-league-grid]')->attr('class'));
    }

    public function testWhoIsFirstOnceEverythingIsCountedAndWhereARunningSeasonIs(): void
    {
        $winners = self::render(self::championship())->filter('[data-league-winner]');
        self::assertSame(
            ['Club table Ana Hill 500', 'Liga 1 Ana Hill 500', 'Liga 2 Dee Stone 249', 'Liga 3 Eve Marsh 140'],
            $winners->each(static fn (Crawler $winner): string => $winner->text()),
        );
        self::assertSame('First place after all 12 rounds', self::render(self::championship())->filter('[data-league-winners] p')->text());

        $running = self::render(self::championship(8));
        self::assertCount(0, $running->filter('[data-league-winners]'));
        self::assertSame('Round 8 results are in', $running->filter('[data-league-season-now] [data-league-latest-in]')->text());

        // Nothing counted yet, nothing to say about it
        self::assertCount(0, self::render(self::championship(0))->filter('[data-league-winners], [data-league-latest-in]'));
    }

    public function testNobodyIsFirstForGoodWhileANightIsAhead(): void
    {
        // Every round counted, but division one makes up round 3 later
        $page = self::render(self::championship()->makeUpNight(3, 'one', '2027-06-05'));
        self::assertCount(0, $page->filter('[data-league-winners]'));
        self::assertStringContainsString('Next night', $page->filter('[data-league-season-now]')->text());
        self::assertSame('running', $page->filter('#league-division-1 [data-league-state]')->attr('data-league-state'));
        self::assertCount(0, $page->filter('#league-division-1 [data-league-final]'));
        self::assertCount(1, $page->filter('#league-division-2 [data-league-final]'), 'nothing is ahead for division two');
    }

    public function testALeagueWhoseDatesComeOneByOneHasNoWinnerAfterItsFirst(): void
    {
        $page = self::render(self::championship(1, 1));
        self::assertSame('First place after 1 round', $page->filter('[data-league-winners] p')->text());
        self::assertSame('The only round is counted.', $page->filter('#league-division-1 [data-league-final]')->text());
        self::assertDoesNotMatchRegularExpression('/winner|champion|final/i', $page->text());
    }

    public function testADivisionWithoutNightsHasNoSayInTheFirstPlaces(): void
    {
        $league = static fn (int $counted): MadeUpLeague => (new MadeUpLeague(['scoring' => ['key' => 'points_table', 'params' => []]], 4, $counted))
            ->divisionWithoutNights('empty', 'Juniors')
            ->division('main', 'Everybody')
            ->team('ana', 'Ana Hill', 'main')
            ->team('kid', 'Kid Moss', 'empty')
            ->result(1, 'main', 'ana', 3000);

        $page = self::render($league(4));
        self::assertSame(['Everybody Ana Hill 25'], $page->filter('[data-league-winner]')->each(static fn (Crawler $winner): string => $winner->text()));

        // While the season runs the first division with nights says where it is
        self::assertSame('Week 2 results are in', self::render($league(2))->filter('[data-league-latest-in]')->text());
    }

    public function testOnlyTablesOfWhoPlayedHereFoldAnybody(): void
    {
        foreach (['now_here', 'now_all'] as $choice) {
            $page = self::render(self::championship(rules: ['divisionTables' => $choice]));
            $one = $page->filter('#league-division-1');
            // Ben is in division two now; Eve is in one, though she plays in three only
            self::assertCount(0, $one->filter('[data-league-folded]'), $choice);
            $count = $page->filter('[data-league-tab-count]')->eq(1);

            if ($choice === 'now_all') {
                self::row($one, 'Eve Marsh');
                self::assertSame(['3', '3 players'], [$count->text(), $count->attr('title')]);
            } else {
                // Her rounds were all played elsewhere: no place in this final table, and it says where she did not play
                self::assertSame('Not ranked: no round played in this division (1 player)', $one->filter('[data-league-unplaced] summary')->text());
                self::assertSame(['2', '2 players'], [$count->text(), $count->attr('title')]);
                self::row(self::render(self::championship(8, rules: ['divisionTables' => $choice]))->filter('#league-division-1'), 'Eve Marsh');
            }

            $overview = self::overview(self::championship(rules: ['divisionTables' => $choice]))->filter('[data-league-table=one]');
            self::assertCount(0, $overview->filter('[data-league-not-played]'), $choice . ': Eve played - in another division');
            self::assertCount(1, $overview->filter('[data-league-row=eve]'), $choice);
        }

        self::assertStringContainsString('never played in this division', self::overview(self::championship())->filter('[data-league-table=one] [data-league-not-played]')->text());
        self::assertStringContainsString('never played here', self::overview(self::championship(8))->filter('[data-league-table=one] [data-league-not-played]')->text());
    }

    public function testWhoWasHereOnlyWithASubstituteIsNotSomebodyWhoNeverPlayed(): void
    {
        $league = static fn (int $counted = 12): MadeUpLeague => self::championship($counted, rules: ['count' => ['key' => 'best_n', 'params' => ['n' => 10, 'substituteNights' => 'not_counted']]])
            ->team('fay', 'Fay Brook', 'two')
            ->result(1, 'two', 'fay', 3000, withSubstitute: true);

        $two = self::render($league(8))->filter('#league-division-2');
        self::assertCount(1, self::row($two, 'Fay Brook')->filter('[data-league-substitute-missed]'));
        // Once it is final she has no place - never "never played in this division"
        self::assertStringContainsString('Fay Brook', self::render($league())->filter('#league-division-2 [data-league-unplaced]')->text());
        self::assertCount(0, $two->filter('[data-league-folded]'));

        // The organiser's overview the same: a row with its mark, and the mark's own words
        $overview = self::overview($league())->filter('[data-league-table=two]');
        self::assertCount(0, $overview->filter('[data-league-not-played]'));
        $mark = $overview->filter('[data-league-row=fay] .mng-cell-marks span');
        self::assertStringContainsString('not count', (string) $mark->attr('title'));
        self::assertSame(['substitute_not_counted'], array_values(array_intersect(self::legend($overview), ['substitute', 'substitute_not_counted'])));
    }

    public function testTheOverviewShowsADroppedMissedWeekWithASubstituteAsNotCounted(): void
    {
        // Two missed rounds of Cid's are dropped: in one of them somebody else played for him
        $league = self::championship(rules: ['count' => ['key' => 'best_n', 'params' => ['n' => 10, 'substituteNights' => 'not_counted']]])->result(3, 'one', 'cid', 3000, withSubstitute: true);
        $overview = self::overview($league)->filter('[data-league-table=one]');
        $cell = $overview->filter('[data-league-row=cid] .lg-struck')->first()->closest('td');
        self::assertNotNull($cell);
        self::assertStringContainsString('not count', (string) $cell->filter('.mng-cell-marks span')->attr('title'));
        self::assertNotContains('substitute', self::legend($overview));
        self::assertContains('substitute_not_counted', self::legend($overview));
    }

    public function testTheOverviewHasShortHeadsWholeNamesInATitleAndMarksBeforeTheValue(): void
    {
        $overview = self::overview(self::championship())->filter('[data-league-table=overall]');
        $head = $overview->filter('thead abbr')->first();
        self::assertSame(['R1', 'Round 1'], [$head->text(), $head->attr('title')]);
        self::assertSame('Ana Hill', $overview->filter('[data-league-row=ana] .lg-name')->attr('title'));
        // Ben's round 1 was in division one, usually he plays in two
        self::assertMatchesRegularExpression('/^L1\s*\(Liga 1\)\s*47$/', $overview->filter('[data-league-row=ben] td.is-week')->first()->text());
        self::assertCount(0, $overview->filter('.mng-table--marks'), 'no slot for marks nobody has');
    }

    public function testADivisionMarkStandsUnderTheValueAndOnAPhoneInAColumnOfItsOwn(): void
    {
        $page = self::render(self::championship());
        $overall = $page->filter('#league-division-overall');
        // The grid: only a value of another division than Ben's usual one, after the value (its own line under it)
        $cells = self::row($overall, 'Ben Frost')->filter('.lg-col-week');
        self::assertMatchesRegularExpression('/^47\s*L1\s*\(Liga 1\)$/', $cells->first()->text());
        self::assertCount(1, $cells->first()->filter('.lg-cell-mark > .lg-division-mark'));
        self::assertCount(0, $cells->eq(6)->filter('.lg-cell-mark'));
        // A phone: every value says where it was played, and nothing in the value itself
        $ben = self::phoneRow($overall, 'Ben Frost');
        self::assertCount(count(self::rounds($ben)), $ben->filter('.lg-row-item-mark > .lg-division-mark'));
        self::assertCount(0, $ben->filter('.lg-row-item-value .lg-division-mark'));
        // ... which the key says to phones; the grid's line is not for them
        self::assertSame('d-sm-none', $overall->filter('[data-league-legend-line=phone_marks]')->attr('class'));
        self::assertSame('d-none d-sm-block', $overall->filter('[data-league-legend-line=overall_mark]')->attr('class'));

        // A division's table: a round played in another one keeps its line and says where
        $two = self::phoneRow($page->filter('#league-division-2'), 'Ben Frost');
        self::assertSame(range(1, 12), self::rounds($two));
        self::assertSame('Round 1 · 6 Jun in L1Played in Liga 1 this round', $two->filter('[data-league-row-week="1"]')->text());
        self::assertCount(0, $two->filter('[data-league-row-missed]'));
    }

    public function testAFinalPhoneRowHasNoLatestRoundAndSaysWhatDoesNotCount(): void
    {
        $overall = self::render(self::yearlyClub())->filter('#league-division-overall');
        self::assertCount(0, $overall->filter('[data-league-row-latest]'));
        self::assertSame('1 Ana Hill L1(Liga 1) 12 of 12 rounds played Total: 500', self::phoneRow($overall, 'Ana Hill')->filter('summary')->text());

        // Her two results over the best 10: struck, and said beside them
        $notes = self::phoneRow($overall, 'Ana Hill')->filter('.lg-row-item-note');
        self::assertSame(['not counted', 'not counted'], $notes->each(static fn (Crawler $note): string => $note->text()));
        self::assertCount(1, $notes->first()->closest('.lg-row-item-value')?->filter('[data-league-dropped]') ?? []);
        self::assertSame('Missed: 5 rounds', self::phoneRow($overall, 'Gus Pike')->filter('[data-league-row-missed]')->text());
    }

    public function testWhatAMissedWeekGetsAndATimeBehindAreSaid(): void
    {
        $league = (new MadeUpLeague(['missedWeek' => ['key' => 'worst_of_week', 'params' => []]], 3, 3, weekNames: [2 => 'Snow night']))
            ->team('ana', 'Ana Hill')->team('ben', 'Ben Frost')
            ->result(1, null, 'ana', 3000)->result(2, null, 'ana', 3000)->result(3, null, 'ana', 3000)
            ->result(1, null, 'ben', 3100)->result(3, null, 'ben', 3100);
        $ben = self::phoneRow(self::render($league), 'Ben Frost');
        self::assertSame([1, 3], self::rounds($ben));
        self::assertStringStartsWith('Missed: 1 week Snow night: ', $ben->filter('[data-league-row-missed]')->text());
        self::assertMatchesRegularExpression('/^\d+:\d{2} behind first place$/', $ben->filter('[data-league-row-behind]')->text());
        self::assertCount(0, $ben->filter('.lg-row-profile'));

        // A night not recorded yet is neither missed nor a bare "…": a phone shows no title
        $page = self::render($league->waiting(2, null));
        self::assertCount(0, $page->filter('[data-league-unplaced], [data-league-winners]'), 'not final: his result may still come');
        $waiting = self::phoneRow($page, 'Ben Frost');
        self::assertSame([1, 2, 3], self::rounds($waiting));
        self::assertStringContainsString('This night is not recorded yet', $waiting->filter('[data-league-row-week="2"] .lg-row-item-why')->text());
        self::assertCount(0, $waiting->filter('[data-league-row-missed]'));
    }

    public function testTheTieRuleIsExplainedOnlyWhereItDecided(): void
    {
        $league = static fn (int $second): MadeUpLeague => (new MadeUpLeague(['scoring' => ['key' => 'points_table', 'params' => ['table' => [10, 8, 6]]], 'tieBreaks' => [['key' => 'latest_week', 'params' => []]]], 2, 2))
            ->team('ana', 'Ana Hill')->team('ben', 'Ben Frost')
            ->result(1, null, 'ana', 3000)->result(1, null, 'ben', 3100)
            ->result(2, null, 'ana', 3000)->result(2, null, 'ben', $second);

        // 10 + 8 each, the last week decides; 20 and 16 need no rule
        self::assertContains('tie_rule', self::legend(self::render($league(2900))));
        self::assertNotContains('tie_rule', self::legend(self::render($league(3100))));

        // 10 in one week, or 6 + 4 in two: fewer weeks played goes first
        $fewer = (new MadeUpLeague(['scoring' => ['key' => 'points_table', 'params' => ['table' => [10, 6, 4]]], 'tieBreaks' => [['key' => 'fewest_weeks', 'params' => []]]], 2, 2))
            ->team('ana', 'Ana Hill')->team('ben', 'Ben Frost')->team('cid', 'Cid Vale')->team('dee', 'Dee Stone')
            ->result(1, null, 'cid', 2900)->result(1, null, 'ana', 3000)
            ->result(2, null, 'ben', 2800)->result(2, null, 'dee', 2900)->result(2, null, 'ana', 3000);
        $table = self::render($fewer);
        self::assertContains('tie_rule', self::legend($table));
        self::assertSame(['1', '1', '3', '4'], $table->filter('[data-league-grid] [data-league-row]')->each(static fn (Crawler $row): string => (string) $row->attr('data-league-rank')));
        self::assertSame('3', self::row($table, 'Ana Hill')->attr('data-league-rank'), 'the same 10 points in two weeks');
    }

    public function testOnePointsListForEverybodyIsAShortChipAndAStruckNumberSaysWhy(): void
    {
        $league = (new MadeUpLeague(['scoring' => ['key' => 'points_table', 'params' => ['table' => range(20, 1)]], 'count' => ['key' => 'best_n', 'params' => ['n' => 2]]], 3, 3))->team('ana', 'Ana Hill');

        foreach ([1, 2, 3] as $week) {
            $league->result($week, null, 'ana', 3000);
        }

        $page = self::render($league);
        self::assertSame('Points 20 → 1', $page->filter('[data-league-rules] li')->first()->text());
        self::assertStringContainsString('20, 19, 18', $page->filter('[data-league-how]')->text());
        self::assertStringContainsString('= does not count (Best 2 of 3 weeks)', $page->filter('[data-league-legend-line=dropped]')->text());
    }

    public function testARowCarriesTheIdsOfLinkedPeopleOnlyAndASoloNameStandsOnce(): void
    {
        $page = self::render(self::championship());
        $overall = $page->filter('#league-division-overall');
        $ana = self::row($overall, 'Ana Hill');
        self::assertSame(self::ANA, $ana->attr('data-league-players'));
        self::assertSame(1, substr_count($ana->filter('.lg-col-team')->text(), 'Ana'));
        self::assertStringContainsString(self::ANA, (string) $ana->filter('a[data-league-person-link]')->attr('href'));

        // A tap on the name opens the player card; a phone's closed line unfolds, so the card is on "View profile" there
        self::assertStringContainsString(self::ANA, (string) $ana->filter('a[data-league-person-link]')->attr('data-player-card'));
        $phone = $overall->filter('[data-league-phone-rows] > li')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'Ana Hill'));
        self::assertCount(0, $phone->filter('summary [data-player-card]'));
        self::assertStringContainsString(self::ANA, (string) $phone->filter('.lg-row-profile')->attr('data-player-card'));

        // Ben's profile is private: his name without a link, and his id nowhere - not even where the page is asked for rows
        $ben = self::row($overall, 'Ben Frost');
        self::assertNull($ben->attr('data-league-players'));
        self::assertCount(0, $ben->filter('a'));
        self::assertStringNotContainsString(self::BEN, $page->html());

        // The button is markup everybody shares; only the page's own style shows it
        self::assertGreaterThan(0, $page->filter('[data-league-jump]')->count());
    }

    public function testThePointsTableSaysTheNumbersOnce(): void
    {
        $two = self::render(self::championship())->filter('#league-division-2');
        self::assertSame('Points 29 → 25', $two->filter('[data-league-rules] li')->first()->text());
        self::assertCount(1, $two->filter('[data-league-points-table]'));
        self::assertStringNotContainsString('29, 27', $two->filter('[data-league-how]')->text());

        self::assertStringNotContainsString('for every round played', $two->filter('[data-league-how]')->text());

        // What the table of places cannot show is said beside it: the points for playing
        $playing = self::render(self::championship(divisionTwo: ['participationPoints' => 3]));
        self::assertStringContainsString('Plus 3 points for every round played', $playing->filter('#league-division-2 [data-league-how]')->text());
        self::assertStringNotContainsString('for every round played', $playing->filter('#league-division-1 [data-league-how]')->text());
        self::assertStringContainsString('Liga 2: Plus 3 points for every round played', $playing->filter('#league-division-overall [data-league-how]')->text());

        $overall = self::render(self::championship())->filter('#league-division-overall [data-league-how]')->text();
        self::assertStringContainsString('Club table: each round brings the points a player earned in the division they played in that day. The best 10 of 12 rounds count', $overall);
    }

    /**
     * A club's yearly table: half of the rounds for a place in it, the divisions without a minimum. Dee has 9 of 12 with her
     * rounds in two; Gus 3 in one and 4 in two = 7; Ida 2 in three, Jon 5 in three.
     */
    public function testWhoMissesTheOverallsMinimumIsFoldedAwayOnceTheTableIsFinal(): void
    {
        $page = self::render(self::yearlyClub());
        $overall = $page->filter('#league-division-overall');

        $block = $overall->filter('details[data-league-unplaced]');
        self::assertNull($block->attr('open'));
        self::assertSame('Not ranked: fewer than 6 rounds played (2 players)', $block->filter('summary')->text());
        self::assertSame(['Jon Reed L3(Liga 3) 5 rounds played Total: 70', 'Ida Pool L3(Liga 3) 2 rounds played Total: 28'], $block->filter('[data-league-unplaced-row]')->each(static fn (Crawler $row): string => $row->text()));
        self::assertSame('018d0000-0000-0000-0000-0000000000c1', $block->filter('[data-league-unplaced-row]')->first()->attr('data-league-players'), '"Jump to my row" finds him');

        // Out of the grid, the phone rows, the key and the tab's number
        $names = $overall->filter('[data-league-grid] [data-league-team], [data-league-phone-rows] [data-league-team]')->each(static fn (Crawler $name): string => $name->text());
        self::assertNotContains('Jon Reed', $names);
        self::assertContains('Gus Pike', $names, '3 rounds in one division and 4 in another are 7');
        self::assertCount(0, $overall->filter('[data-league-no-place]'));
        self::assertNotContains('no_place', self::legend($overall));
        $count = $page->filter('[data-league-tab-count]')->first();
        self::assertSame([(string) $overall->filter('[data-league-grid] [data-league-row]')->count(), '6 players'], [$count->text(), $count->attr('title')]);

        // Said once in "How scoring works", and as a chip - in the overall only
        $how = $overall->filter('[data-league-how]')->text();
        self::assertSame(1, substr_count($how, '6 rounds played'), $how);
        self::assertContains('At least 6 rounds played', $overall->filter('[data-league-rules] li')->each(static fn (Crawler $chip): string => $chip->text()));

        // The divisions ask for nothing: both are ranked there
        self::assertNotSame('', self::row($page->filter('#league-division-1'), 'Gus Pike')->attr('data-league-rank'));
        self::assertNotSame('', self::row($page->filter('#league-division-3'), 'Jon Reed')->attr('data-league-rank'));
        self::assertCount(0, $page->filter('#league-division-3 [data-league-unplaced]'));
        self::assertStringNotContainsString('6 rounds played', $page->filter('#league-division-1')->text());

        // One points list for everybody: the overall's own sentence says it, again once
        $plain = self::render(self::yearlyClub(rules: ['divisionScoring' => null]))->filter('#league-division-overall [data-league-how]')->text();
        self::assertStringContainsString('For a place in it: at least 6 rounds played', $plain);
        self::assertSame(1, substr_count($plain, '6 rounds played'), $plain);

        // The organiser keeps the rows, and reads why
        $overview = self::overview(self::yearlyClub())->filter('[data-league-table=overall]');
        self::assertCount(1, $overview->filter('[data-league-row=jon]'));
        self::assertSame('Not ranked: fewer than 6 rounds played', $overview->filter('[data-league-no-place]')->text());
        self::assertCount(0, self::overview(self::yearlyClub(8))->filter('[data-league-no-place]'));
    }

    public function testWhileTheSeasonRunsWhoMissesTheMinimumIsARow(): void
    {
        $overall = self::render(self::yearlyClub(8))->filter('#league-division-overall');
        self::assertCount(0, $overall->filter('[data-league-unplaced]'));
        self::assertNull(self::row($overall, 'Jon Reed')->attr('data-league-rank') ?: null);
        self::assertSame('Not ranked yet: fewer than 6 rounds played so far', $overall->filter('[data-league-legend-line=no_place]')->text());

        // Every round counted, a night still ahead: not final
        $ahead = self::render(self::yearlyClub()->makeUpNight(3, 'one', '2027-06-05'))->filter('#league-division-overall');
        self::assertCount(0, $ahead->filter('[data-league-unplaced]'));
        self::row($ahead, 'Jon Reed');
    }

    public function testAFinalTableWithNobodyRankedStaysATable(): void
    {
        $overall = self::render(self::yearlyClub(overall: ['minWeeks' => 13]))->filter('#league-division-overall');
        self::assertCount(0, $overall->filter('[data-league-unplaced]'));
        self::assertCount(8, $overall->filter('[data-league-grid] [data-league-row]'));
        self::assertSame('Not ranked: fewer than 13 rounds played', $overall->filter('[data-league-legend-line=no_place]')->text());

        // Somebody listed in a division nobody played in: their block, no table without a row
        $empty = self::render(self::championship()->division('four', 'Liga 4', 'L4')->team('kit', 'Kit Lane', 'four'))->filter('#league-division-4');
        self::assertCount(0, $empty->filter('[data-league-grid], [data-league-phone-rows]'));
        self::assertSame(['Kit Lane'], $empty->filter('[data-league-folded-row]')->each(static fn (Crawler $row): string => $row->text()));
    }

    public function testTheLeaguesOwnMinimumReadsWellInAFinalDivisionTable(): void
    {
        $rules = ['count' => ['key' => 'best_n', 'params' => ['n' => 10, 'minWeeks' => 6]]];
        $page = self::render(self::yearlyClub(overall: [], rules: $rules));
        // Gus: 3 in one, 4 in two - "in this division" says why he has no place in either, the overall ranks him
        self::assertSame('Not ranked: fewer than 6 rounds played in this division (1 player)', $page->filter('#league-division-1 [data-league-unplaced] summary')->text());
        self::assertStringStartsWith('Gus Pike 3 rounds played', $page->filter('#league-division-1 [data-league-unplaced-row]')->text());
        self::row($page->filter('#league-division-overall'), 'Gus Pike');
        // Eve never played in one: her own block
        self::assertSame(['Eve Marsh'], $page->filter('#league-division-1 [data-league-folded-row]')->each(static fn (Crawler $row): string => $row->text()));
        self::assertSame('3 players', $page->filter('[data-league-tab-count]')->eq(1)->attr('title'), 'not "played here": he did too');

        // In every locale, the week's and the round's word
        foreach (['cs' => 'Bez pořadí: méně než 6 odehraných kol v této divizi (1 hráč)', 'ja' => '順位なし：このディビジョンでのプレイが6節未満 (1人)'] as $locale => $text) {
            self::assertSame($text, self::render(self::yearlyClub(overall: [], rules: $rules), $locale)->filter('#league-division-1 [data-league-unplaced] summary')->text());
        }
    }

    public function testTheNumberSaidIsTheOneTheRowsBearOut(): void
    {
        // Total time, every week counts, a missed one has the time limit: who played 2 of 4 is ranked, so the number is the
        // minimum - never "fewer than 4"
        $league = static fn (array $missed): MadeUpLeague => (new MadeUpLeague(['missedWeek' => $missed, 'count' => ['key' => 'best_n', 'params' => ['minWeeks' => 2]]], 4, 4))
            ->team('ana', 'Ana Hill')->team('ben', 'Ben Frost')->team('cid', 'Cid Vale')
            ->result(1, null, 'ana', 3000)->result(2, null, 'ana', 3000)->result(3, null, 'ana', 3000)->result(4, null, 'ana', 3000)
            ->result(1, null, 'ben', 3100)->result(2, null, 'ben', 3100)
            ->result(1, null, 'cid', 3200);
        self::assertSame('Not ranked: fewer than 2 weeks played (1 player)', self::render($league(['key' => 'worst_of_week', 'params' => []]))->filter('[data-league-unplaced] summary')->text());
        // Without a value for a missed week all four have to be played
        self::assertSame('Not ranked: fewer than 4 weeks played (2 players)', self::render($league(['key' => 'not_counted', 'params' => []]))->filter('[data-league-unplaced] summary')->text());
    }

    /**
     * The championship with half of the rounds asked for in the overall table, and three who played now and then.
     *
     * @param array<string, mixed> $overall
     * @param array<string, mixed> $rules
     */
    private static function yearlyClub(int $counted = 12, array $overall = ['minWeeks' => 6], array $rules = []): MadeUpLeague
    {
        $league = self::championship($counted, rules: $rules + ['overall' => ['key' => 'all_results', 'params' => ['name' => 'Club table', 'n' => 10] + $overall]])
            ->team('gus', 'Gus Pike', 'two')
            ->team('ida', 'Ida Pool', 'three')
            ->team('jon', 'Jon Reed', 'three', [new LeagueViewPerson('Jon R.', 'cz', 'JONR', true, '018d0000-0000-0000-0000-0000000000c1')]);

        foreach (['gus' => ['one' => [1, 2, 3], 'two' => [5, 6, 7, 8]], 'ida' => ['three' => [1, 2]], 'jon' => ['three' => [1, 3, 4, 5, 6]]] as $team => $divisions) {
            foreach ($divisions as $division => $rounds) {
                foreach (array_filter($rounds, static fn (int $round): bool => $round <= $counted) as $round) {
                    $league->result($round, $division, $team, $team === 'gus' ? 3500 : 3900);
                }
            }
        }

        return $league;
    }

    private static function phoneRow(Crawler $panel, string $name): Crawler
    {
        $row = $panel->filter('[data-league-phone-row]')->reduce(static fn (Crawler $row): bool => $row->filter('[data-league-team]')->text() === $name);
        self::assertCount(1, $row, $name);

        return $row;
    }

    /**
     * @return list<int> the rounds an unfolded phone row lists
     */
    private static function rounds(Crawler $row): array
    {
        return $row->filter('[data-league-row-list] > li')->each(static fn (Crawler $line): int => (int) $line->attr('data-league-row-week'));
    }

    private static function row(Crawler $panel, string $name): Crawler
    {
        $row = $panel->filter('[data-league-grid] [data-league-row]')->reduce(static fn (Crawler $row): bool => $row->filter('[data-league-team]')->text() === $name);
        self::assertCount(1, $row, $name);

        return $row;
    }

    /**
     * @return list<string>
     */
    private static function legend(Crawler $panel): array
    {
        return $panel->filter('[data-league-legend-line]')->each(static fn (Crawler $line): string => (string) $line->attr('data-league-legend-line'));
    }

    private static function render(MadeUpLeague $league, string $locale = 'en'): Crawler
    {
        $container = self::getContainer();
        $container->get('translator')->setLocale($locale);
        $tables = $container->get(LeaguePublicTablesBuilder::class)->build($league->view($container->get(LeagueRulesResolver::class)));

        return new Crawler($container->get(Environment::class)->render('league/_tables.html.twig', ['tables' => $tables]));
    }

    private static function overview(MadeUpLeague $league): Crawler
    {
        $container = self::getContainer();
        $container->get('translator')->setLocale('en');

        $view = $league->view($container->get(LeagueRulesResolver::class));

        return new Crawler($container->get(Environment::class)->render('league_manage/_overview_tables.html.twig', ['league' => $view, 'tables' => $container->get(LeaguePublicTablesBuilder::class)->build($view)]));
    }

    /**
     * @param array<string, mixed> $divisionTwo more scoring params of division two
     * @param array<string, mixed> $rules other rules than below
     */
    private static function championship(int $counted = 12, int $rounds = 12, array $divisionTwo = [], array $rules = []): MadeUpLeague
    {
        $points = static fn (int ...$table): array => ['table' => $table, 'afterTable' => 'last'];
        $league = new MadeUpLeague($rules + [
            'scoring' => ['key' => 'points_table', 'params' => $points(50, 47, 45)],
            'count' => ['key' => 'best_n', 'params' => ['n' => 10]],
            'divisionsFrom' => 'event',
            'divisionScoring' => ['one' => $points(50, 47, 45), 'two' => $points(29, 27, 25) + $divisionTwo, 'three' => $points(14, 13, 12)],
            'overall' => ['key' => 'all_results', 'params' => ['name' => 'Club table', 'position' => 'first']],
            'seasonWord' => 'round',
        ], $rounds, $counted);
        $league->division('one', 'Liga 1', 'L1')->division('two', 'Liga 2', 'L2')->division('three', 'Liga 3', 'L3')
            ->team('ana', 'Ana Hill', 'one', [new LeagueViewPerson('Ana H.', 'cz', 'ANAH', true, self::ANA)])
            ->team('ben', 'Ben Frost', 'two', [new LeagueViewPerson('Ben Frost', null, null, false, null)])
            ->team('cid', 'Cid Vale', 'one')
            ->team('dee', 'Dee Stone', 'two')
            ->team('eve', 'Eve Marsh', 'one');

        for ($round = 1; $round <= $counted; $round++) {
            $league->result($round, 'one', 'ana', 3000)->result($round, $round <= 6 ? 'one' : 'two', 'ben', 3100)->result($round, 'three', 'eve', 4000);

            if ($round !== 3 && $round !== 7) {
                $league->result($round, 'one', 'cid', 3200);
            }

            if ($round > 3) {
                $league->result($round, 'two', 'dee', 3300);
            }
        }

        return $league;
    }
}
