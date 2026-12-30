<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OwnIconFinder;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\SpotlightSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Community page's fact cards and People (docs/features/home-feed/phase-1-community.md) at World and at a country,
 * and the privacy floor of a tiny country.
 */
final class CommunityFactsTest extends WebTestCase
{
    use QueryCountAssertions;
    use SpotlightSeeding;

    public function testTheWorld(): void
    {
        $browser = $this->browserWithNumbers();
        $this->setPeriod('world', 'month', ['puzzles' => 38288, 'pieces' => 19_600_000, 'seconds' => 138_668_400, 'puzzlers' => 900, 'countries' => 60, 'new_puzzlers' => 614, 'busiest_weekday' => 6, 'favourite_pieces' => 500, 'favourite_pieces_puzzles' => 15_700,
            'prev_puzzles' => 34_186, 'prev_pieces' => 19_600_000, 'prev_seconds' => 150_000_000, 'prev_puzzlers' => 880, 'prev_countries' => 57, 'prev_new_puzzlers' => 620]);

        $crawler = $browser->request('GET', '/en/puzzlers');
        self::assertResponseIsSuccessful();

        $month = $crawler->filter('#community-facts-month');
        self::assertSame('38.3K', trim($month->filter('#fact-month-puzzles .community-fact-value')->text()));
        self::assertSame('38288 puzzles finished in the last 30 days, up 12% on the 30 days before', trim($month->filter('#fact-month-puzzles .visually-hidden')->text()));
        // The change against the 30 days before: percent for volumes, a difference for people and countries
        self::assertSame('· compared with the 30 days before', trim($month->filter('.community-window-compared')->text()));
        self::assertSame('▲12%', trim($month->filter('#fact-month-puzzles .community-fact-delta')->text()));
        self::assertStringContainsString('is-same', (string) $month->filter('#fact-month-pieces .community-fact-delta')->attr('class'));
        self::assertStringContainsString('is-down', (string) $month->filter('#fact-month-hours .community-fact-delta')->attr('class'));
        self::assertSame('▲3', trim($month->filter('#fact-month-countries .community-fact-delta')->text()));
        self::assertCount(0, $month->filter('#fact-month-busiest .community-fact-delta'));
        self::assertSame('19.6M', trim($month->filter('#fact-month-pieces .community-fact-value')->text()));
        self::assertSame('hours on the clock', trim($month->filter('#fact-month-hours .community-fact-caption')->text()));
        self::assertSame('60', trim($month->filter('#fact-month-countries .community-fact-value')->text()));
        self::assertSame('614', trim($month->filter('#fact-month-new .community-fact-value')->text()));
        self::assertSame('Sat', trim($month->filter('#fact-month-busiest .community-fact-value')->text()));
        self::assertSame('favourite piece count · 41% of puzzles', trim($month->filter('#fact-month-favourite .community-fact-caption')->text()));
        self::assertCount(0, $month->filter('#fact-month-rank'), 'the world has no rank');

        // People: the links to the leaderboard and everybody
        self::assertSelectorExists('.community-people-foot a[href="/en/ladder/solo/500-pieces"]');
        self::assertSelectorExists('.community-people-foot a[href="/en/puzzlers/all"]');
    }

    public function testACountryIsSetAgainstTheWorld(): void
    {
        $browser = $this->browserWithNumbers();
        $this->setPeriod('world', 'month', ['puzzles' => 1000, 'countries' => 60]);
        // Small previous values: a difference, not a percent
        $this->setPeriod('cz', 'month', ['pieces' => 60_000, 'prev_puzzles' => 20, 'prev_pieces' => 12_000, 'prev_seconds' => 36_000, 'prev_puzzlers' => 12]);
        $this->setPeriod('cz', 'month', ['puzzles' => 76, 'puzzlers' => 40, 'country_rank' => 4]);

        $crawler = $browser->request('GET', '/en/puzzlers?scope=cz');
        self::assertResponseIsSuccessful();

        $month = $crawler->filter('#community-facts-month');
        self::assertSame('#4', trim($month->filter('#fact-month-rank .community-fact-value')->text()));
        self::assertCount(0, $crawler->filter('#community-facts-all_time .community-fact-delta'), 'All time compares with nothing');
        self::assertSame('of 60 countries', trim($month->filter('#fact-month-rank .community-fact-caption')->text()));
        self::assertSame('▲56', trim($month->filter('#fact-month-puzzles .community-fact-delta')->text()));
        self::assertSame('▲48K', trim($month->filter('#fact-month-pieces .community-fact-delta')->text()));
        self::assertStringEndsWith(', up 56 on the 30 days before', trim($month->filter('#fact-month-puzzles .visually-hidden')->text()));
        self::assertSame('7.6%', trim($month->filter('#fact-month-share .community-fact-value')->text()));
        self::assertCount(0, $month->filter('#fact-month-countries'), 'countries puzzling is the world\'s');

        self::assertSelectorTextContains('.community-people-column[data-list="newest"]', 'Public players with at least one result');
        // The country leaderboard is for members: a guest gets the lock and the members modal
        self::assertCount(1, OwnIconFinder::find($crawler->filter('.community-people-foot a[href="/en/ladder/solo/500-pieces/country/cz"][data-bs-target="#membersExclusiveModal"]'), 'lock'));
    }

    public function testAMemberGoesStraightToTheCountryLeaderboard(): void
    {
        $browser = $this->browserWithNumbers();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/puzzlers?scope=cz');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.community-people-foot a[href="/en/ladder/solo/500-pieces/country/cz"]:not([data-bs-toggle])');
    }

    /**
     * The privacy floor (docs/features/home-feed/phase-1-community.md, "for Jan"): below 5 active people a country's
     * period shows one line and no number anywhere - not in a hidden panel, an attribute or an accessible name.
     */
    public function testATinyCountryShowsNoNumberInAnyPeriod(): void
    {
        $browser = $this->browserWithNumbers();

        foreach (['week', 'month', 'last_month', 'all_time'] as $period) {
            $this->setPeriod('cz', $period, ['puzzles' => 987_654, 'pieces' => 876_543, 'seconds' => 7_654_321, 'puzzlers' => 4, 'new_puzzlers' => 3, 'country_rank' => 7, 'favourite_pieces' => 1234, 'favourite_pieces_puzzles' => 321]);
        }

        $crawler = $browser->request('GET', '/en/puzzlers?scope=cz');
        self::assertResponseIsSuccessful();

        foreach (['week', 'month', 'last_month', 'all_time'] as $period) {
            $panel = $crawler->filter('#community-facts-' . $period);
            self::assertCount(0, $panel->filter('.community-fact'), $period);
            self::assertStringContainsString('Fewer than 5 puzzlers from this country', $panel->text(), $period);
        }

        // Only the page's own time in the head is left out: a second like 1798123427 has "1234" in it by chance
        $html = (string) preg_replace('~(<meta name="msp-rendered-at" content=")\d+(")~', '$1$2', (string) $browser->getResponse()->getContent(), 1, $times);
        self::assertSame(1, $times);
        foreach (['987,654', '987654', '876,543', '876543', '2,126', '1,234', '1234'] as $number) {
            self::assertStringNotContainsString($number, $html, $number);
        }
        // The place, and no colour that begins like it
        $place = '~#7(?![0-9a-f])~i';
        self::assertDoesNotMatchRegularExpression($place, $html);
        self::assertSelectorNotExists('.community-facts-small');

        // From 5 active people on, the numbers show
        $this->setPeriod('cz', 'month', ['puzzlers' => 5]);
        $crawler = $browser->request('GET', '/en/puzzlers?scope=cz');
        self::assertCount(1, $crawler->filter('#community-facts-month #fact-month-puzzles'));
        self::assertMatchesRegularExpression($place, (string) $browser->getResponse()->getContent());
        // The note sits under the panels (it names its own 30-day window), so it shows whatever period is open
        self::assertCount(1, $crawler->filter('.community-facts-small'));
        self::assertSelectorTextContains('.community-facts-small', 'A small community.');
        self::assertCount(0, $crawler->filter('#community-facts-week .community-fact'));

        // A previous window of 4 people: no delta, it would give their activity away
        $this->setPeriod('cz', 'month', ['prev_puzzlers' => 4, 'prev_puzzles' => 3, 'prev_new_puzzlers' => 1]);
        $crawler = $browser->request('GET', '/en/puzzlers?scope=cz');
        self::assertCount(0, $crawler->filter('#community-facts-month .community-fact-delta'));
        self::assertCount(0, $crawler->filter('#community-facts-month .community-window-compared'));

        $this->setPeriod('cz', 'month', ['prev_puzzlers' => 5]);
        $crawler = $browser->request('GET', '/en/puzzlers?scope=cz');
        self::assertCount(1, $crawler->filter('#fact-month-puzzles .community-fact-delta'));
    }

    public function testACountryNobodyLivesInSaysSoInAWord(): void
    {
        $browser = $this->browserWithNumbers();

        foreach (['/en/puzzlers?scope=fj', '/en/players-from-country/fj'] as $url) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();

            foreach (['week', 'month', 'last_month', 'all_time'] as $period) {
                $panel = $crawler->filter('#community-facts-' . $period);
                self::assertCount(1, $panel, $url . ' ' . $period);
                self::assertCount(0, $panel->filter('.community-fact'), $url . ' ' . $period);
                self::assertStringContainsString('Fewer than 5 puzzlers from this country', $panel->text(), $url . ' ' . $period);
            }

            self::assertSame('Sept', trim($crawler->filter('#community-period-tab-last_month')->text()), $url);
            self::assertCount(4, $crawler->filter('.community-most-active-empty'), $url);
        }
    }

    public function testAQuietWorldPeriodSaysSoInAWord(): void
    {
        $browser = $this->browserWithNumbers();
        $this->setPeriod('world', 'week', ['puzzles' => 0, 'pieces' => 0, 'seconds' => 0]);

        $crawler = $browser->request('GET', '/en/puzzlers');

        self::assertSame('No puzzles finished in the last 7 days yet.', trim($crawler->filter('#community-facts-week .community-facts-note')->text()));
    }

    public function testAllTimeNeverNamesAYear(): void
    {
        $browser = $this->browserWithNumbers();
        // An imported result reaches back decades: the window must not say "since 1984" (Jan 2026-12-09)
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE community_period_stats SET period_start = '1984-07-21 00:00:00' WHERE period = 'all_time'",
        );

        $crawler = $browser->request('GET', '/en/puzzlers');

        self::assertSame('so far', trim($crawler->filter('#community-facts-all_time .community-window')->text()));
        self::assertStringNotContainsString('1984', (string) $browser->getResponse()->getContent());
    }

    public function testBeforeTheFirstRecalculationOnlyTheSwitchRenders(): void
    {
        $browser = $this->browserWithNumbers();
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM community_period_stats');

        $crawler = $browser->request('GET', '/en/puzzlers');

        self::assertResponseIsSuccessful();
        self::assertCount(4, $crawler->filter('[data-testid="community-period"] [role="tab"]'));
        self::assertCount(0, $crawler->filter('.community-facts-panel'));
        self::assertSelectorExists('.community-most-active');
    }

    public function testShowMoreRevealsPeopleAlreadyInThePage(): void
    {
        $browser = $this->browserWithNumbers();
        $this->clearSpotlightNumbers();

        for ($i = 1; $i <= 12; $i++) {
            $this->seedSpotlightPlayer('Busy puzzler ' . $i, 'cz', favoritesCount: $i, solvedTotal: $i, registeredAt: sprintf('-%d days', $i));
        }

        $crawler = $browser->request('GET', '/en/puzzlers?scope=cz');
        self::assertResponseIsSuccessful();

        $followed = $crawler->filter('.community-people-column[data-list="followed"]');
        self::assertSame('players-spotlight-more', $followed->attr('data-controller'));
        self::assertCount(10, $followed->filter('.community-people-list > li'));
        self::assertCount(5, $followed->filter('.community-people-list > li.community-people-extra[data-players-spotlight-more-target="extra"]'));
        self::assertCount(1, $followed->filter('button.show-rest[data-action="players-spotlight-more#reveal"]'));
        self::assertCount(1, $followed->filter('a.community-see-all[href="/en/puzzlers/all?scope=cz&sort=followed"]'));
        self::assertStringContainsString('★ 12', $followed->filter('.community-people-list > li')->first()->text());

        $newest = $crawler->filter('.community-people-column[data-list="newest"] .community-people-list > li')->first();
        self::assertStringContainsString('Busy puzzler 1', $newest->text());
        self::assertStringContainsString('joined yesterday', $newest->text());
        self::assertCount(0, $newest->filter('.players-person-rank'));
    }

    public function testFactsCostTwoStatements(): void
    {
        $browser = $this->browserWithNumbers();
        $this->startCountingQueries($browser);

        $browser->request('GET', '/en/puzzlers?scope=cz');
        self::assertResponseIsSuccessful();

        $sql = $this->executedSql($browser);
        $count = static fn (string $fragment): int => count(array_filter($sql, static fn (string $statement): bool => str_contains($statement, $fragment)));

        // The facts statement; the Most active statement reads its window start from the same table in a subquery
        self::assertSame(1, $count('busiest_weekday, busiest_puzzles'));
        self::assertSame(1, $count('LEFT JOIN competition_series cs ON cs.id = c.series_id'));
        self::assertSame(1, $count("'all_time' AS period"));
    }

    private function browserWithNumbers(): KernelBrowser
    {
        $browser = self::createClient();
        $this->recalculateCommunityStats();

        return $browser;
    }

    /**
     * @param array<string, int> $values
     */
    private function setPeriod(string $scope, string $period, array $values): void
    {
        $database = self::getContainer()->get(Connection::class);

        foreach ($values as $column => $value) {
            assert(preg_match('/^[a-z0-9_]+$/', $column) === 1);

            $database->executeStatement(
                "UPDATE community_period_stats SET {$column} = :value WHERE scope = :scope AND period = :period",
                ['value' => $value, 'scope' => $scope, 'period' => $period],
                ['value' => ParameterType::INTEGER],
            );
        }
    }
}
