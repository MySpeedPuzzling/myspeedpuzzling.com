<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Component\PuzzleTimes;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\LeaderboardSeeding;
use SpeedPuzzling\Web\Tests\LiveComponentBrowserRequests;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\OwnIconFinder;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The leaderboard renders only its top rows; "show more" / "show all" reveal the rest, while
 * filters, ranks, statistics and the chart keep working on the whole list
 * (docs/features/seo/implementation-plan-2026-10.md, WS-C).
 *
 * Solo leaderboard of PUZZLE_500_01 - best time per player, PLAYER_PRIVATE is hidden from these viewers:
 *   1. PLAYER_ADMIN 1200 s, 2. PLAYER_REGULAR 1750 s, 3. PLAYER_WITH_STRIPE 2100 s, 4. PLAYER_WITH_FAVORITES 3000 s
 */
final class PuzzleTimesLeaderboardLimitTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use LeaderboardSeeding;
    use LiveComponentBrowserRequests;
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testOnlyTheTopRowsAreRenderedWhileStatisticsDescribeTheWholeLeaderboard(): void
    {
        $client = self::createClient();
        $this->seedPairs(PuzzleFixture::PUZZLE_500_01, 1);

        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500, limit: 2)->render()->crawler();

        self::assertSame([PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR], $this->rowKeys($crawler));
        self::assertSame(['1', '2'], $this->ranks($crawler));
        self::assertCount(0, $crawler->filter('tr.lb-gap-row'));
        self::assertCount(2, $crawler->filter('.ls-list tr.lb-row'), 'The times fade while others come');
        self::assertSame('4 times', $crawler->filter('[data-testid="times-title"]')->text());
        self::assertCount(1, $crawler->filter('.puzzle-first.puzzle-after-list [data-testid="puzzle-sign-in"]'), 'A few times: the list first, then signing in');
        self::assertCount(0, $crawler->filter('.ls-list .puzzle-category-types, .ls-list .dropdown, .ls-list .ls-list'), 'What filters them does not');

        // The counts describe all 4 rows
        self::assertStringContainsString('Solo 4', $crawler->filter('.puzzle-category-types')->text());

        self::assertSame('Show 2 more', $this->buttonText($crawler, '.show-more-button'));
        self::assertCount(0, $crawler->filter('.show-more-all'), 'The next tap shows the rest anyway.');

        // One more time and the numbers are there. The median is that of all 5 - of the 2 visible ones it would be 00:24:35
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_01, 1);
        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500, limit: 2)->render()->crawler();
        self::assertStringContainsString('00:35:00', $crawler->filter('.ls-list [data-testid="puzzle-numbers"]')->text());
    }

    /**
     * One to four times say nothing together: only the list (docs/features/puzzle-page.md "A few times")
     */
    public function testAFewTimesAreOnlyTheList(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $extras = '[data-testid="puzzle-numbers"], [data-testid="leaderboard-chart-card"], .times-bar .filter-pill';

        $few = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500)->render()->crawler();
        self::assertCount(0, $few->filter($extras));
        self::assertCount(4, $few->filter('tr.lb-row'));

        // The fifth brings them all, and a filter that leaves fewer than five keeps the way out of it
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_01, 1);
        $component = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500);
        self::assertCount(3, $component->render()->crawler()->filter($extras));
        $filtered = $component->set('onlyFirstTries', true)->render()->crawler();
        self::assertLessThan(5, $filtered->filter('tr.lb-row')->count());
        self::assertGreaterThan(0, $filtered->filter('.times-bar .filter-pill')->count());
        self::assertCount(0, $filtered->filter('[data-testid="puzzle-numbers"], [data-testid="leaderboard-chart-card"]'), 'Its fastest time would say its first row twice');
    }

    /**
     * Without a membership the switch only switches lists: none where only Solo has results, or nobody has any. A member has
     * a prediction for each kind (docs/features/puzzle-page.md "The switch")
     */
    public function testTheSwitchIsThereOnlyWhereItLeadsSomewhere(): void
    {
        $client = self::createClient();
        $switch = '.puzzle-category-types';

        foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($client, $viewer);
            }

            $always = $viewer === PlayerFixture::PLAYER_WITH_STRIPE ? 1 : 0;
            foreach ([PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_9000] as $soloOnlyOrNobody) {
                self::assertCount($always, $this->mountSoloLeaderboard($client, $soloOnlyOrNobody, 1000)->render()->crawler()->filter($switch));
            }
        }

        $this->seedPairs(PuzzleFixture::PUZZLE_1000_02, 1);
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        self::assertSame(['Solo'], $this->openKind($this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_1000_02, 1000)->render()->crawler()));
    }

    public function testWhereOnlyPairsHaveATimeTheirListComesUpWithoutAMembership(): void
    {
        $client = self::createClient();
        $this->seedPairs(PuzzleFixture::PUZZLE_9000, 1);

        $component = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_9000, 9000);
        $guest = $component->render()->crawler();
        self::assertSame(['Pair'], $this->openKind($guest));
        self::assertCount(1, $guest->filter('tr.lb-row'));
        // Later the kind is the viewer's own choice
        self::assertSame(['Solo'], $this->openKind($component->call('changeResultsCategory', ['category' => 'solo'])->render()->crawler()));

        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_9000;
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        self::assertSame(['Pair'], $this->openKind($client->request('GET', $url)));

        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame(['Solo'], $this->openKind($client->request('GET', $url)), 'The kind of the card');
    }

    /**
     * What is free comes before a lock: everybody's numbers, or the list itself where there are only a few times
     */
    public function testWithoutAMembershipAndATimeEverybodysTimesComeBeforeTheLock(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_9000, 4);
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_9000;

        $few = $client->request('GET', $url);
        self::assertCount(1, $few->filter('.puzzle-everybody--leads tr.lb-row')->first());
        self::assertCount(1, $few->filter('.puzzle-me.puzzle-after-list [data-testid="estimate-card-locked"]'));

        $this->seedSoloTime(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_FAVORITES, 7000);
        $many = $client->request('GET', $url);
        self::assertCount(1, $many->filter('[data-testid="puzzle-numbers"]'), 'Once on the page');
        self::assertCount(1, $many->filter('.puzzle-first:has([data-testid="puzzle-numbers"]) + .puzzle-me [data-testid="estimate-card-locked"]'));
        self::assertCount(0, $many->filter('.puzzle-after-list, .puzzle-everybody--leads'));

        // With a time of their own that leads, and the numbers stand with the list
        $this->seedSoloTime(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_REGULAR, 6000);
        $solved = $client->request('GET', $url);
        self::assertCount(0, $solved->filter('.puzzle-first'));
        self::assertCount(1, $solved->filter('.puzzle-everybody [data-testid="puzzle-numbers"]'));
    }

    /**
     * The page keeps the prediction through every re-render only while its card is the same one for the browser: its id never
     * comes and goes with the viewer's results of a kind
     */
    public function testTheViewersCardKeepsItsIdOnATabWithoutTheirResults(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $client->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        self::assertCount(1, $page->filter('#puzzle-me > #my-times'));
        self::assertCount(1, $page->filter('#puzzle-me > #puzzle-estimate'));

        $empty = $client->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_9000);
        self::assertCount(0, $empty->filter('#my-times'));
        self::assertCount(1, $empty->filter('#puzzle-me > #puzzle-estimate'));
    }

    /**
     * The place in the viewer's card is the one among everybody, whatever filter is on; the line above the list tells the other one
     */
    public function testAFilterDoesNotMoveTheViewersPlace(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        // 20 repeats and 20 first tries before the viewer's own first try
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_1000_04, 40);
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle_solving_time SET first_attempt = true WHERE puzzle_id = :puzzle AND seconds_to_solve <= 5020",
            ['puzzle' => PuzzleFixture::PUZZLE_1000_04],
        );
        $this->seedSoloTime(PuzzleFixture::PUZZLE_1000_04, PlayerFixture::PLAYER_WITH_STRIPE, 6000, firstAttempt: true);

        $component = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_1000_04, 1000);
        $all = $component->render()->crawler();
        self::assertSame('#41 of 41', $all->filter('[data-testid="my-rank"]')->text());
        self::assertSame('My row', $all->filter('[data-testid="times-my-place"]')->text());

        $firstTries = $component->set('onlyFirstTries', true)->render()->crawler();
        self::assertSame('21 times', $firstTries->filter('[data-testid="times-title"]')->text());
        self::assertSame('#41 of 41', $firstTries->filter('[data-testid="my-rank"]')->text());
        self::assertStringStartsWith('#21 of 21', $firstTries->filter('[data-testid="times-my-place"]')->text());
    }

    public function testAGuestIsToldWhatSigningInBringsAndGetsNoFilters(): void
    {
        $client = self::createClient();
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_01, 1);

        $guest = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500)->render()->crawler();
        self::assertCount(1, $guest->filter('[data-testid="puzzle-sign-in"]'));
        self::assertCount(1, $guest->filter('[data-testid="puzzle-numbers"]'));
        self::assertCount(0, $guest->filter('.filter-pill, .filter-sheet, [data-testid="puzzle-me"], .puzzle-everybody--leads'));

        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        $free = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500)->render()->crawler();
        self::assertCount(0, $free->filter('[data-testid="puzzle-sign-in"]'));
        self::assertCount(1, $free->filter('[data-testid="puzzle-numbers"]'));
        self::assertCount(1, $free->filter('[data-testid="filters-locked"]'));

        // The skill tiers are for members: nobody else gets a lock beside every name
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $member = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500)->render()->crawler();
        self::assertGreaterThan(1, $member->filter('.times-people .rank-icon')->count());
        // Right behind the name in one holder, so it stays at the last word of a name on two lines (_times.scss)
        self::assertSameSize($member->filter('.times-people .rank-icon'), $member->filter('.times-people .lb-name-tier > a.lb-name + .rank-icon'));
        self::assertSameSize($member->filter('.times-people a.lb-name'), $guest->filter('.times-people a.lb-name'));
        self::assertCount(0, $guest->filter('.times-people .rank-icon'));
        self::assertCount(0, $free->filter('.times-people .rank-icon'));

        // A player who opted out of rankings has no sign either, a lock would say "pay for it" to somebody who has paid
        self::assertCount(1, $member->filter('#leaderboard-row-' . PlayerFixture::PLAYER_REGULAR . ' .rank-icon'));
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $row = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500)->render()->crawler()->filter('#leaderboard-row-' . PlayerFixture::PLAYER_REGULAR);
        self::assertCount(1, $row->filter('.times-people a.lb-name'));
        self::assertCount(0, $row->filter('.times-people .rank-icon'));
    }

    public function testNoButtonsWhenEveryRowFits(): void
    {
        $client = self::createClient();

        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500)->render()->crawler();

        self::assertCount(4, $this->rowKeys($crawler));
        self::assertCount(0, $crawler->filter('.show-more-button'));
        self::assertCount(0, $crawler->filter('.show-more-all'));
    }

    public function testShowMoreRevealsTheNextRowsAndShowAllTheRest(): void
    {
        $this->withTheOldButtons();
        $client = self::createClient();
        $solvers = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_1000_04, 250);
        $component = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_1000_04, 1000);

        $crawler = $component->render()->crawler();
        self::assertSame(array_slice($solvers, 0, PuzzleTimes::DEFAULT_LIMIT), $this->rowKeys($crawler));
        self::assertSame('Show 100 more', $this->buttonText($crawler, '.show-more-button'));
        self::assertSame('Show all', $this->buttonText($crawler, '.show-more-all'));

        $crawler = $component->call('showMore')->render()->crawler();
        self::assertSame(array_slice($solvers, 0, 200), $this->rowKeys($crawler));
        self::assertSame('200', $this->ranks($crawler)[199]);
        self::assertSame('Show 50 more', $this->buttonText($crawler, '.show-more-button'));
        self::assertCount(0, $crawler->filter('.show-more-all'), 'The next tap shows the rest anyway.');

        $crawler = $component->call('showAll')->render()->crawler();
        self::assertSame($solvers, $this->rowKeys($crawler));
        self::assertCount(0, $crawler->filter('.show-more-button'));
        self::assertCount(0, $crawler->filter('.show-more-all'));
        self::assertSame(250, $this->limitOf($component));
    }

    public function testFilteredLeaderboardIsSlicedFromItsTopAgain(): void
    {
        $this->withTheOldButtons();
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        // 150 first attempts: the "first attempts only" filter keeps all of them
        $solvers = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_1000_04, 150, firstAttempt: true);
        $component = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_1000_04, 1000);

        self::assertCount(150, $this->rowKeys($component->call('showAll')->render()->crawler()));

        $crawler = $component->set('onlyFirstTries', true)->render()->crawler();

        self::assertSame(array_slice($solvers, 0, PuzzleTimes::DEFAULT_LIMIT), $this->rowKeys($crawler));
        self::assertSame('Show 50 more', $this->buttonText($crawler, '.show-more-button'));
        self::assertCount(0, $crawler->filter('.show-more-all'), 'The next tap shows the rest anyway.');
    }

    /**
     * @return iterable<string, array{string, bool|string}>
     */
    public static function provideFilters(): iterable
    {
        yield 'first attempts only' => ['onlyFirstTries', true];
        yield 'unboxed only' => ['onlyUnboxed', true];
        yield 'favorite players only' => ['onlyFavoritePlayers', true];
        yield 'my pairs / teams only' => ['onlyMyTeams', true];
        yield 'country' => ['country', 'cz'];
    }

    #[DataProvider('provideFilters')]
    public function testChangingAnyFilterResetsTheLimit(string $filter, bool|string $value): void
    {
        $client = self::createClient();
        // The filters are for members. With a row of their own further down "Show more" would continue after it, so this one leads
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_ADMIN);
        $component = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500, limit: 2);

        $component->call('showMore');
        self::assertSame(2 + PuzzleTimes::DEFAULT_LIMIT, $this->limitOf($component));

        $component->set($filter, $value);
        self::assertSame(PuzzleTimes::DEFAULT_LIMIT, $this->limitOf($component));
    }

    /**
     * Live re-sends models nobody touched (the country select's "" after every render): a value that leaves the list as it
     * is keeps the rows "Show more" revealed
     *
     * @return iterable<string, array{string, bool|string|null}>
     */
    public static function provideUnchangedFilters(): iterable
    {
        yield 'first attempts only, still off' => ['onlyFirstTries', false];
        yield 'unboxed only, still off' => ['onlyUnboxed', false];
        yield 'favorite players only, still off' => ['onlyFavoritePlayers', false];
        yield 'my pairs / teams only, still off' => ['onlyMyTeams', false];
        yield 'all countries, as the select sends it' => ['country', ''];
        yield 'all countries' => ['country', null];
    }

    #[DataProvider('provideUnchangedFilters')]
    public function testAnUnchangedFilterKeepsTheRevealedRows(string $filter, null|bool|string $value): void
    {
        $client = self::createClient();
        $component = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500, limit: 2);

        $component->call('showMore');
        $component->set($filter, $value);
        $component->call('showMore');

        self::assertSame(2 + 2 * PuzzleTimes::DEFAULT_LIMIT, $this->limitOf($component));
    }

    public function testAllCountriesAgainStartsFromTheTop(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $component = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500, limit: 2);

        $component->set('country', 'cz')->call('showMore');
        self::assertSame(2 * PuzzleTimes::DEFAULT_LIMIT, $this->limitOf($component));

        // "All countries" the way the select sends it
        $component->set('country', '');
        self::assertSame(PuzzleTimes::DEFAULT_LIMIT, $this->limitOf($component));
    }

    public function testSwitchingTheCategoryResetsTheLimit(): void
    {
        $client = self::createClient();
        $component = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500, limit: 2);

        $component->call('showMore');

        // Clicking the tab that is already open keeps what the visitor has revealed
        $component->call('changeResultsCategory', ['category' => 'solo']);
        self::assertSame(2 + PuzzleTimes::DEFAULT_LIMIT, $this->limitOf($component));

        $component->call('changeResultsCategory', ['category' => 'duo']);
        self::assertSame(PuzzleTimes::DEFAULT_LIMIT, $this->limitOf($component));
    }

    public function testThePlaceOfAPairIsAlsoThePartnersOwn(): void
    {
        $client = self::createClient();
        // In the pair of TIME_12, which PLAYER_REGULAR added
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_PRIVATE);
        $connection = self::getContainer()->get(Connection::class);

        for ($i = 1; $i <= 9; $i++) {
            $connection->executeStatement(
                "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type, team, finished_at_precision)
                SELECT gen_uuid_v7(), :player, puzzle_id, 5000 + :i, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type, CAST(:team AS json), finished_at_precision FROM puzzle_solving_time WHERE id = :id",
                [
                    'player' => PlayerFixture::PLAYER_ADMIN,
                    'i' => $i,
                    'team' => json_encode(['team_id' => null, 'puzzlers' => [['player_id' => PlayerFixture::PLAYER_ADMIN, 'player_name' => null], ['player_id' => null, 'player_name' => 'Guest ' . $i]]], JSON_THROW_ON_ERROR),
                    'id' => PuzzleSolvingTimeFixture::TIME_12,
                ],
            );
        }

        $component = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_1000_01, 1000);
        $crawler = $component->call('changeResultsCategory', ['category' => 'duo'])->render()->crawler();

        self::assertCount(1, $crawler->filter('[data-testid="puzzle-me"] .rank-share-you .rank-share-bar'));
    }

    public function testOwnRowFarBelowTheTopRowsComesWithItsNeighbours(): void
    {
        // 250 solvers at 5010, 5020 ... 7500 s; the viewer's 6505 s is 151st - two rows either side join it
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $solvers = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_1000_04, 250, secondsBetween: 10);
        $this->seedSoloTime(PuzzleFixture::PUZZLE_1000_04, PlayerFixture::PLAYER_WITH_STRIPE, 6505);

        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_1000_04, 1000)->render()->crawler();

        self::assertSame(
            [...array_slice($solvers, 0, PuzzleTimes::DEFAULT_LIMIT), $solvers[148], $solvers[149], PlayerFixture::PLAYER_WITH_STRIPE, $solvers[150], $solvers[151]],
            $this->rowKeys($crawler),
        );
        self::assertSame(['149', '150', '151', '152', '153'], array_slice($this->ranks($crawler), -5));

        // One "⋯" row counting rows 101-148, right above the neighbourhood; the viewer's row stays the target of "My row"
        $gap = $crawler->filter('tr.lb-gap-row');
        self::assertCount(1, $gap);
        self::assertSame('⋯ 48 more', trim($gap->filter('.lb-gap-count')->text()));
        self::assertCount(1, $gap->filter('form[data-turbo-stream] button[type="submit"]'), 'Short enough for one tap');
        self::assertSame('leaderboard-row-' . $solvers[148], $gap->nextAll()->first()->attr('id'));
        self::assertStringContainsString(
            'is-own',
            (string) $crawler->filter('#leaderboard-row-' . PlayerFixture::PLAYER_WITH_STRIPE)->attr('class'),
        );
        self::assertSame(
            '#leaderboard-row-' . PlayerFixture::PLAYER_WITH_STRIPE,
            $crawler->filter('a[href^="#leaderboard-row-"]')->attr('href'),
        );

        // 100 of the 250 others are slower; 6505 s - 6000 s (the 100th) = 505 s
        self::assertSame('#151 of 251', $crawler->filter('[data-testid="my-rank"]')->text());
        // Far down, the way to the row above the list as well; the place stands in the card alone
        self::assertCount(1, $crawler->filter('a[href^="#leaderboard-row-"]:not(.numbers__link)'));
        self::assertSame('My row', $crawler->filter('[data-testid="times-my-place"]')->text());
        // 151 of 251 = 60.16 %, rounded up
        self::assertSame('top 60.2%', trim($crawler->filter('.numbers__own [data-testid="rank-share"]')->text()));
        self::assertSame(['8:25 from the top 100'], $this->standing($crawler));

        // "Show more" continues after the viewer's rows (154-251), the gap row fills 101-148
        self::assertSame('Show 98 more', $this->buttonText($crawler, '.show-more-button'));
    }

    public function testGapRowRevealsEveryRowItCounts(): void
    {
        // The viewer's 7405 s is 241st: the neighbourhood is 239-243, so rows 101-238 are hidden at first
        $this->withTheOldButtons();
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $solvers = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_1000_04, 250, secondsBetween: 10);
        $this->seedSoloTime(PuzzleFixture::PUZZLE_1000_04, PlayerFixture::PLAYER_WITH_STRIPE, 7405);
        $component = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_1000_04, 1000);

        $gap = $component->render()->crawler()->filter('tr.times-left-out');
        self::assertSame('⋯ 138 more', trim($gap->text()));
        // Tappable - its own action, not the "Show more" under the table
        $button = $gap->filter('button[data-action="live#action"][data-live-action-param="revealGap"]');
        self::assertCount(1, $button);
        self::assertSame('Show 138 more', $button->attr('title'));

        // All 138 at once: the ranking runs on without a break down to the viewer's rows; 244-251 stay below
        $crawler = $component->call('revealGap')->render()->crawler();
        self::assertCount(0, $crawler->filter('tr.times-left-out'));
        self::assertSame([...array_slice($solvers, 0, 240), PlayerFixture::PLAYER_WITH_STRIPE, $solvers[240], $solvers[241]], $this->rowKeys($crawler));
        self::assertSame(array_map(strval(...), range(1, 243)), $this->ranks($crawler));
        self::assertSame('Show 8 more', $this->buttonText($crawler, '.show-more-button'));
    }

    public function testShowMoreContinuesAfterTheViewersRowsAndLeavesTheGapToItsRow(): void
    {
        // The viewer's 6505 s is 151st of 251: rows 1-100, a gap of 101-148, then 149-153
        $this->withTheOldButtons();
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $solvers = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_1000_04, 250, secondsBetween: 10);
        $this->seedSoloTime(PuzzleFixture::PUZZLE_1000_04, PlayerFixture::PLAYER_WITH_STRIPE, 6505);
        $component = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_1000_04, 1000);

        $crawler = $component->call('showMore')->render()->crawler();
        self::assertSame(
            [...array_slice($solvers, 0, PuzzleTimes::DEFAULT_LIMIT), $solvers[148], $solvers[149], PlayerFixture::PLAYER_WITH_STRIPE, ...array_slice($solvers, 150)],
            $this->rowKeys($crawler),
        );
        self::assertSame('⋯ 48 more', trim($crawler->filter('tr.times-left-out')->text()));
        self::assertCount(0, $crawler->filter('.show-more-button'));
        self::assertCount(0, $crawler->filter('.show-more-all'));

        // Another list starts with just the neighbours below the viewer again
        $component->set('onlyUnboxed', true)->set('onlyUnboxed', false);
        $puzzleTimes = $component->component();
        self::assertInstanceOf(PuzzleTimes::class, $puzzleTimes);
        self::assertSame(PuzzleTimes::NEIGHBOURS, $puzzleTimes->belowOwnRow);
        self::assertSame(PuzzleTimes::DEFAULT_LIMIT, $puzzleTimes->limit);
    }

    /**
     * Reported 2026-10-09 on Brunch Crunch, first tries only, the viewer 328th: "⋯ 125 more" and "Show 100 more" did
     * nothing after the first tap, and both meant the same thing. A member's filters hold the country select, whose "All
     * countries" is "" while the prop is null, so the browser re-sends `country: ""` with every request - the filters'
     * onUpdated hook reset the limit before each tap. Now the gap row fills the gap above the viewer's rows and "Show
     * more" continues after them. This drives the leaderboard the way the browser does, from the puzzle page on.
     */
    public function testGapRowAndShowMoreWorkLikeInTheBrowserWithTheSelectResent(): void
    {
        $this->withTheOldButtons();
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        // 450 first tries at 5010 ... 9500 s; the viewer's first try (8255 s) is 326th of 451, the neighbourhood 324-328
        $solvers = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_1000_04, 450, firstAttempt: true, secondsBetween: 10, country: 'cz');
        $this->seedSoloTime(PuzzleFixture::PUZZLE_1000_04, PlayerFixture::PLAYER_WITH_STRIPE, 8255, firstAttempt: true);
        $topRows = array_slice($solvers, 0, PuzzleTimes::DEFAULT_LIMIT);
        $abovePlayer = [$solvers[323], $solvers[324], PlayerFixture::PLAYER_WITH_STRIPE];

        $page = $client->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04);
        self::assertResponseIsSuccessful();
        $leaderboard = $this->leaderboardRoot($page);

        // Czech solvers and the British viewer: the member gets the country select, and the browser re-sends it
        self::assertSame(['country' => ''], self::modelsTheBrowserResends($leaderboard));

        $leaderboard = $this->leaderboardRoot($this->browserLiveRequest($client, $leaderboard, updated: ['onlyFirstTries' => true]));
        self::assertSame([...$topRows, ...$abovePlayer, $solvers[325], $solvers[326]], $this->rowKeys($leaderboard));
        self::assertSame('⋯ 223 more', trim($leaderboard->filter('tr.times-left-out')->text()));
        self::assertSame('Show 100 more', $this->buttonText($leaderboard, '.show-more-button'));

        // "Show more" twice: the rows after the viewer's, to the end - the gap stays
        $leaderboard = $this->tapLikeTheBrowser($client, $leaderboard, 'button[data-live-action-param="showMore"]');
        self::assertSame([...$topRows, ...$abovePlayer, ...array_slice($solvers, 325, 102)], $this->rowKeys($leaderboard));
        self::assertSame('⋯ 223 more', trim($leaderboard->filter('tr.times-left-out')->text()));
        self::assertSame('Show 23 more', $this->buttonText($leaderboard, '.show-more-button'));

        $leaderboard = $this->tapLikeTheBrowser($client, $leaderboard, 'button[data-live-action-param="showMore"]');
        self::assertSame([...$topRows, ...$abovePlayer, ...array_slice($solvers, 325)], $this->rowKeys($leaderboard));
        self::assertSame('⋯ 223 more', trim($leaderboard->filter('tr.times-left-out')->text()));
        self::assertCount(0, $leaderboard->filter('.show-more-button'));

        // The gap row: all 223 rows between, the whole ranking without a break
        $leaderboard = $this->tapLikeTheBrowser($client, $leaderboard, 'tr.times-left-out button');
        self::assertSame([...array_slice($solvers, 0, 325), PlayerFixture::PLAYER_WITH_STRIPE, ...array_slice($solvers, 325)], $this->rowKeys($leaderboard));
        self::assertSame(array_map(strval(...), range(1, 451)), $this->ranks($leaderboard));
        self::assertCount(0, $leaderboard->filter('tr.times-left-out'));
        self::assertTrue(self::renderedLiveProps($leaderboard)['onlyFirstTries'], 'Still the first tries');
    }

    public function testGapRowCountReadsNaturallyInCzech(): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get(TranslatorInterface::class);

        self::assertSame('další 1', $translator->trans('puzzle_times.leaderboard.hidden_rows', ['%count%' => 1], 'messages', 'cs'));
        self::assertSame('další 3', $translator->trans('puzzle_times.leaderboard.hidden_rows', ['%count%' => 3], 'messages', 'cs'));
        self::assertSame('dalších 497', $translator->trans('puzzle_times.leaderboard.hidden_rows', ['%count%' => 497], 'messages', 'cs'));
    }

    public function testNeighboursRightBelowTheTopRowsJoinThemWithoutAGap(): void
    {
        // The viewer's 6015 s is 102nd: rows 100 to 104 are shown, straight after the top 100
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $solvers = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_1000_04, 250, secondsBetween: 10);
        $this->seedSoloTime(PuzzleFixture::PUZZLE_1000_04, PlayerFixture::PLAYER_WITH_STRIPE, 6015);

        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_1000_04, 1000)->render()->crawler();

        self::assertSame(
            [...array_slice($solvers, 0, 101), PlayerFixture::PLAYER_WITH_STRIPE, $solvers[101], $solvers[102]],
            $this->rowKeys($crawler),
        );
        self::assertCount(0, $crawler->filter('tr.lb-gap-row'));
    }

    public function testOwnRowAmongTheTopRowsStillShowsTheRowsBelowIt(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500, limit: 2)->render()->crawler();

        self::assertSame(
            [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES],
            $this->rowKeys($crawler),
        );
        self::assertCount(0, $crawler->filter('tr.lb-gap-row'));
        // Every row is shown already - nothing for the buttons under the table
        self::assertCount(0, $crawler->filter('.show-more-button'));
    }

    public function testPositionLineOfTheFastestIsJustTheRank(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500)->render()->crawler();

        self::assertSame('#1 of 4', $crawler->filter('[data-testid="my-rank"]')->text());
        // In the top 10 the row is right under the chart - only the number above it links there
        self::assertCount(0, $crawler->filter('a[href^="#leaderboard-row-"]:not(.numbers__link)'));
        self::assertSame([], $this->standing($crawler));
    }

    public function testPositionLineOfASmallLeaderboardHasNoPercentage(): void
    {
        // 3rd of 4 - a share of three other people says little, the gap to the fastest does
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500)->render()->crawler();

        self::assertSame('#3 of 4', $crawler->filter('[data-testid="my-rank"]')->text());
        self::assertSame(['15:00 behind the fastest'], $this->standing($crawler));
    }

    public function testTheAverageStaysNextToOnesOwnBest(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_01, 1);
        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500)->render()->crawler();

        self::assertSame(
            ['Your best', 'Fastest', 'Median', 'Average'],
            $crawler->filter('[data-testid="my-best"] dt, [data-testid="puzzle-numbers"] dt')->each(static fn (Crawler $label): string => $label->text()),
        );
        self::assertCount(1, $crawler->filter('.numbers__own a[href^="#leaderboard-row-"][data-controller="jump-link"]'));
    }

    public function testRowsShowTheirGapsToTheFastestAndToTheNextFasterTime(): void
    {
        $client = self::createClient();

        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500)->render()->crawler();

        self::assertSame([], $this->gaps($crawler, PlayerFixture::PLAYER_ADMIN));
        // 2nd place: the one above is the fastest - the same number in both columns, the first left out on a phone (is-same)
        self::assertSame(['9:10', '9:10'], $this->gaps($crawler, PlayerFixture::PLAYER_REGULAR));
        self::assertCount(1, $crawler->filter('#leaderboard-row-' . PlayerFixture::PLAYER_REGULAR . ' .times-gap.is-same'));
        self::assertCount(1, $crawler->filter('#leaderboard-row-' . PlayerFixture::PLAYER_REGULAR . ' .times-gap:not(.is-same) .bi-arrow-up'));
        // 3rd place: behind the fastest, then behind the 2nd place (00:34:10)
        self::assertSame(['15:00', '5:50'], $this->gaps($crawler, PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertCount(1, OwnIconFinder::find($crawler->filter('#leaderboard-row-' . PlayerFixture::PLAYER_WITH_STRIPE . ' .times-gap'), 'crown'));
    }

    /**
     * The cells give up their table boxes in every look (_times.scss), so the table a screen reader hears stands in the roles:
     * each row has a cell for every head, in the same order
     */
    public function testEveryRowKeepsACellForEveryColumnHead(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_FAVORITES);

        $table = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500)->render()->crawler()->filter('#puzzle-times');

        self::assertSame('table', $table->attr('role'));
        $heads = $table->filter('[role="columnheader"]')->each(static fn (Crawler $head): string => $head->attr('aria-label') ?? trim($head->text()));
        self::assertSame(['#', 'Name', 'Date', 'Details', 'Applause and comments', 'Behind the fastest', 'Behind the one above', 'Time'], $heads);

        $table->filter('tr.times-row')->each(static function (Crawler $row) use ($heads): void {
            self::assertSame('row', $row->attr('role'));
            self::assertCount(count($heads), $row->filter('[role="cell"]'));
            // The date never gives way: the first in its line, in every row
            self::assertCount(1, $row->filter('.times-under > .times-date:first-child time[datetime]'));
            // One tap target: the row clicks its link to the result, the name keeps its own to the player
            self::assertCount(1, $row->filter('.times-time a[data-row-link-target="link"][data-turbo-frame="modal-frame"]'));
        });

        $own = $table->filter('tr.is-own');
        self::assertCount(1, $own);
        self::assertSame('leaderboard-row-' . PlayerFixture::PLAYER_WITH_FAVORITES, $own->attr('id'));
        // Once, right after the name however long it is: whether it stands beside or under it is the room's question (_times.scss)
        self::assertCount(1, $own->filter('.label-pill--you'));
        self::assertSame('You', trim($own->filter('.lb-player-you > a.lb-name + .label-pill--you')->text()));
    }

    public function testTiedTimesShareTheRankOfTheRowAbove(): void
    {
        $client = self::createClient();
        $this->tieThreePlayersForSecondPlace();

        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500)->render()->crawler();

        // Equal times, the older one first
        self::assertSame(
            [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR],
            $this->rowKeys($crawler),
        );
        self::assertSame(['1', '2', '2', '2'], $this->ranks($crawler));
    }

    public function testNeighbourhoodKeepsTiedRanks(): void
    {
        // The viewer's 6500 s ties with the 150th solver and was finished earlier, so it comes first
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $solvers = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_1000_04, 250, secondsBetween: 10);
        $this->seedSoloTime(PuzzleFixture::PUZZLE_1000_04, PlayerFixture::PLAYER_WITH_STRIPE, 6500);

        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_1000_04, 1000)->render()->crawler();

        self::assertSame(
            [$solvers[147], $solvers[148], PlayerFixture::PLAYER_WITH_STRIPE, $solvers[149], $solvers[150]],
            array_slice($this->rowKeys($crawler), -5),
        );
        self::assertSame(['148', '149', '150', '150', '152'], array_slice($this->ranks($crawler), -5));
        self::assertSame('#150 of 251', $crawler->filter('[data-testid="my-rank"]')->text());
    }

    public function testChromeIsKeptOutOfSearchSnippets(): void
    {
        $client = self::createClient();
        $this->seedPairs(PuzzleFixture::PUZZLE_500_01, 1);

        $crawler = $this->mountSoloLeaderboard($client, PuzzleFixture::PUZZLE_500_01, 500, limit: 2)->render()->crawler();

        self::assertCount(1, $crawler->filter('div.puzzle-category-types[data-nosnippet]'));
        self::assertCount(1, $crawler->filter('div.times-bar[data-nosnippet] [data-testid="times-title"]'));
        self::assertCount(1, $crawler->filter('p[data-testid="puzzle-sign-in"][data-nosnippet]'));
        self::assertCount(1, $crawler->filter('div[data-nosnippet] > .show-more-button'));
    }

    /**
     * @return list<string>
     */
    private function openKind(Crawler $crawler): array
    {
        return $crawler->filter('.puzzle-category-types [aria-current="true"]')->each(
            static fn (Crawler $kind): string => (string) preg_replace('/\W*\d+\W*$/', '', trim($kind->text())),
        );
    }

    private function mountSoloLeaderboard(KernelBrowser $client, string $puzzleId, int $piecesCount, null|int $limit = null): TestLiveComponent
    {
        $data = [
            'puzzleId' => $puzzleId,
            'piecesCount' => $piecesCount,
        ];

        if ($limit !== null) {
            $data['limit'] = $limit;
        }

        $component = $this->createLiveComponent('PuzzleTimes', $data, $client);
        $component->setRouteLocale('en');

        return $component;
    }

    /**
     * PLAYER_WITH_FAVORITES (TIME_04, 7 days ago) and PLAYER_WITH_STRIPE (TIME_05, 6 days ago) get
     * PLAYER_REGULAR's best time (TIME_36, 1750 s, 3 days ago)
     */
    private function tieThreePlayersForSecondPlace(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET seconds_to_solve = 1750 WHERE id IN (:first, :second)',
            ['first' => PuzzleSolvingTimeFixture::TIME_04, 'second' => PuzzleSolvingTimeFixture::TIME_05],
        );
    }

    private function leaderboardRoot(Crawler $crawler): Crawler
    {
        $root = $crawler->filter('[data-live-name-value="PuzzleTimes"]');
        self::assertCount(1, $root);

        return $root;
    }

    /**
     * A tap on a button of the leaderboard: the action it names, sent the way the browser sends it
     */
    private function tapLikeTheBrowser(KernelBrowser $client, Crawler $leaderboard, string $button): Crawler
    {
        $action = (string) $leaderboard->filter($button)->last()->attr('data-live-action-param');
        self::assertNotSame('', $action);

        return $this->leaderboardRoot($this->browserLiveRequest($client, $leaderboard, $action));
    }

    private function limitOf(TestLiveComponent $component): int
    {
        $puzzleTimes = $component->component();
        self::assertInstanceOf(PuzzleTimes::class, $puzzleTimes);

        return $puzzleTimes->limit;
    }

    /**
     * @return list<string>
     */
    private function rowKeys(Crawler $crawler): array
    {
        return $crawler->filter('tr[id^="leaderboard-row-"]')->each(
            static fn (Crawler $row): string => substr((string) $row->attr('id'), strlen('leaderboard-row-')),
        );
    }

    /**
     * @return list<string>
     */
    private function gaps(Crawler $crawler, string $rowKey): array
    {
        // Two fixed slots per row - an empty one is not a gap
        return array_values(array_filter($crawler->filter('#leaderboard-row-' . $rowKey . ' .times-gap')->each(
            static fn (Crawler $gap): string => trim($gap->text()),
        ), static fn (string $gap): bool => $gap !== ''));
    }

    /**
     * @return list<string>
     */
    private function ranks(Crawler $crawler): array
    {
        return $crawler->filter('tr[id^="leaderboard-row-"] td.times-place')->each(
            static fn (Crawler $cell): string => trim($cell->text()),
        );
    }

    /**
     * The buttons as they were: their Live actions are still there, they go together with the switch and the tests that call this
     */
    private function withTheOldButtons(): void
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_TIMES_IN_STEPS', 'nobody');
    }

    private function buttonText(Crawler $crawler, string $button): string
    {
        return trim($crawler->filter($button)->text());
    }

    /**
     * How far the next goal is - on the closed line of the viewer's times
     *
     * @return list<string>
     */
    private function standing(Crawler $crawler): array
    {
        return $crawler->filter('.my-attempts-fold > summary [data-testid="my-next-goal"]')->each(static fn (Crawler $goal): string => trim($goal->text()));
    }
}
