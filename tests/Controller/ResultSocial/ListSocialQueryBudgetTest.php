<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LeaderboardSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TimesBoardOnScreen;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The lists' compact applause + comments control (docs/features/home-feed/phase-3-reactions-share.md "Everywhere",
 * 2026-12-11) and the Recent activity page's footers cost one applause statement and one comments statement per list -
 * a Times board, each "Show more" answer, the Recent activity page - never one per row; for a viewer who hid both
 * nothing at all and no control in the markup. The puzzle page is pinned in PuzzleDetailQueryBudgetTest, Solved puzzles
 * in ProfileSocialTest, the feed's group rows in HomeFeedGroupSocialTest.
 */
final class ListSocialQueryBudgetTest extends WebTestCase
{
    use LeaderboardSeeding;
    use QueryCountAssertions;

    private const string BOARD = '/en/ladder/solo/500-pieces';

    public function testATimesBoardAndItsAddedRowsReadTheControlsOnceEach(): void
    {
        $measured = [];
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 60, firstSeconds: 100);
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at)
            SELECT gen_uuid_v7(), id, :fan, 'applause', " . TestClock::SQL_NOW . ' FROM puzzle_solving_time WHERE puzzle_id = :puzzle AND seconds_to_solve = 101',
            ['fan' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzle' => PuzzleFixture::PUZZLE_500_05],
        );

        foreach ([null, true, false] as $optedOut) {
            $browser = $optedOut === null ? $this->client(null) : $this->client(PlayerFixture::PLAYER_REGULAR, $optedOut);

            $browser->request('GET', self::BOARD);
            $this->startCountingQueries($browser);
            $page = $browser->request('GET', self::BOARD);
            self::assertResponseIsSuccessful();
            $board = $page->filter('[data-live-name-value="LadderTable"]');
            $measured[] = $this->queryCount($browser);

            $onScreen = new TimesBoardOnScreen($board);
            $this->startCountingQueries($browser);
            // The viewer stands far down: the gap row opens the rows above theirs
            $onScreen->tap($browser, $onScreen->hasGapRow() ? 'down' : 'more');
            $measured[] = $this->queryCount($browser);

            $controls = substr_count($board->html(), 'class="social-compact');
            $added = substr_count($onScreen->answers, 'class="social-compact');

            if ($optedOut === true) {
                self::assertSame(0, $controls + $added, 'A control for a viewer who hid applause and comments');
            } elseif ($optedOut === false) {
                self::assertGreaterThanOrEqual(25, $controls, 'The board\'s rows carry no control');
                self::assertGreaterThanOrEqual(25, $added, 'The added rows carry no control');
                // Only the row with a number says how many digits it has (times/_row.html.twig)
                self::assertSame(['--times-applause-digits: 1'], $board->filter('tr.times-row[style]')->extract(['style']));
            }
            self::ensureKernelShutdown();
        }

        [$guestBoard, $guestRows, $boardHidden, $rowsHidden, $board, $rows] = $measured;
        // A guest has no times of their own to ask for
        self::assertSame([3, 3], [$guestBoard, $guestRows], 'guest');
        self::assertSame($boardHidden + 2, $board, 'The board reads applause and comments once each');
        self::assertSame($rowsHidden + 2, $rows, 'The "Show more" answer reads applause and comments once each');
        // The whole board / the added rows' answer as measured 2026-12-11 (the menu row's solve check gone since 2026-12-19), and
        // since 2026-12-28 one more each for the viewer's own times on the listed puzzles, for their cards (GetTimesOnListedPuzzles)
        self::assertSame([8, 6], [$board, $rows]);
    }

    public function testTheRecentActivityPageReadsTheFootersOnceEach(): void
    {
        // The page's items + the footers' applause counts and comment summaries (one statement each for the list)
        self::assertSame(3, $this->measureRecentActivity(null), 'guest');
        // + the session's account and profile, the layout's two badges, the viewer's best times
        self::assertSame(8, $this->measureRecentActivity(PlayerFixture::PLAYER_WITH_FAVORITES), 'signed in');
    }

    private function measureRecentActivity(null|string $viewerId): int
    {
        $browser = $this->client($viewerId);
        // A guest sees the hands only where somebody applauded
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at)
            SELECT gen_uuid_v7(), id, :fan, 'applause', " . TestClock::SQL_NOW . '
            FROM (SELECT id FROM puzzle_solving_time WHERE suspicious = false AND player_id <> :fan ORDER BY tracked_at DESC LIMIT 20) newest
            ON CONFLICT DO NOTHING',
            ['fan' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        $browser->request('GET', '/en/recent-activity');
        $this->startCountingQueries($browser);
        $page = $browser->request('GET', '/en/recent-activity');
        self::assertResponseIsSuccessful();
        $footers = $page->filter('[id^="sc-activity-"]');

        self::assertGreaterThan(1, $footers->count(), 'One footer only - the budget would not catch one statement per row');
        // A guest's sign-in comes back to the page, never to the component's endpoint
        if ($viewerId === null) {
            self::assertStringContainsString('return=/en/recent-activity', (string) $footers->filter('a.rx-clap')->first()->attr('href'));
        }

        $count = $this->queryCount($browser);
        self::ensureKernelShutdown();

        return $count;
    }

    private function client(null|string $viewerId, bool $optedOut = false): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();

        if ($viewerId !== null) {
            self::getContainer()->get(Connection::class)->executeStatement(
                'UPDATE player SET reactions_opted_out = :out, comments_opted_out = :out WHERE id = :id',
                ['out' => $optedOut ? 'true' : 'false', 'id' => $viewerId],
            );
            TestingLogin::asPlayer($browser, $viewerId);
        }

        return $browser;
    }
}
