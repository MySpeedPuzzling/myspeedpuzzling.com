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

    public function testALongSeasonUnfoldsItsRoundsOnAPhoneAndAShortOneShowsThem(): void
    {
        $long = self::render(self::championship(8))->filter('#league-division-overall');
        $row = $long->filter('[data-league-phone-row]')->first();
        self::assertNull($row->filter('details[data-league-row-fold]')->attr('open'));
        // The line: place, name, the latest counted round with its value, the total - no link a tap could hit
        self::assertSame('R8', $row->filter('summary [data-league-row-latest] .lg-row-week-label')->text());
        self::assertCount(0, $row->filter('summary a'));
        self::assertCount(12, $row->filter('details .lg-row-week'));
        self::assertCount(1, $row->filter('.lg-row-more a[data-league-person-link]'));

        $short = self::render(self::championship(4, 6))->filter('#league-division-overall');
        self::assertCount(0, $short->filter('[data-league-row-fold]'));
        self::assertCount(6, $short->filter('[data-league-phone-row]')->first()->filter('.lg-row-week'));

        // The wide grid opens at the latest counted round
        self::assertSame('8', $long->filter('[data-league-grid]')->attr('data-league-latest'));
        self::assertStringNotContainsString('lg-grid-wrap--long', (string) $long->filter('[data-league-grid]')->attr('class'));
    }

    public function testTheWinnersOfAFinalSeasonAndWhereARunningOneIs(): void
    {
        $winners = self::render(self::championship())->filter('[data-league-winner]');
        self::assertSame(
            ['Club table Ana Hill 500', 'Liga 1 Ana Hill 500', 'Liga 2 Dee Stone 249', 'Liga 3 Eve Marsh 140'],
            $winners->each(static fn (Crawler $winner): string => $winner->text()),
        );

        $running = self::render(self::championship(8));
        self::assertCount(0, $running->filter('[data-league-winners]'));
        self::assertSame('Round 8 results are in', $running->filter('[data-league-season-now] [data-league-latest-in]')->text());

        // Nothing counted yet, nothing to say about it
        self::assertCount(0, self::render(self::championship(0))->filter('[data-league-winners], [data-league-latest-in]'));
    }

    public function testARowCarriesTheIdsOfLinkedPeopleOnlyAndASoloNameStandsOnce(): void
    {
        $page = self::render(self::championship());
        $overall = $page->filter('#league-division-overall');
        $ana = self::row($overall, 'Ana Hill');
        self::assertSame(self::ANA, $ana->attr('data-league-players'));
        self::assertSame(1, substr_count($ana->filter('.lg-col-team')->text(), 'Ana'));
        self::assertStringContainsString(self::ANA, (string) $ana->filter('a[data-league-person-link]')->attr('href'));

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

    /**
     * @param array<string, mixed> $divisionTwo more scoring params of division two
     */
    private static function championship(int $counted = 12, int $rounds = 12, array $divisionTwo = []): MadeUpLeague
    {
        $points = static fn (int ...$table): array => ['table' => $table, 'afterTable' => 'last'];
        $league = new MadeUpLeague([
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
