<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LeaderboardSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TimesBoardOnScreen;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The lists' compact applause + comments control (docs/features/home-feed/phase-3-reactions-share.md "Everywhere",
 * 2026-12-11) and the Recent activity page's footers cost one applause statement and one comments statement per list -
 * a Times board, each "Show more" answer, the Recent activity page - never one per row; with applause and comments off
 * (FEED_REACTIONS / FEED_COMMENTS 0) nothing at all and no control in the markup. The puzzle page is pinned in
 * PuzzleDetailQueryBudgetTest, Solved puzzles in ProfileSocialTest, the feed's group rows in HomeFeedGroupSocialTest.
 */
final class ListSocialQueryBudgetTest extends WebTestCase
{
    use LeaderboardSeeding;
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string BOARD = '/en/ladder/solo/500-pieces';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testATimesBoardAndItsAddedRowsReadTheControlsOnceEach(): void
    {
        $measured = [];

        foreach ([false, true] as $social) {
            $browser = $this->client($social, PlayerFixture::PLAYER_REGULAR);

            if ($social === false) {
                // Seeded once - the rows stay for the second client (one test transaction)
                $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 60, firstSeconds: 100);
            }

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

            if ($social) {
                self::assertGreaterThanOrEqual(25, $controls, 'The board\'s rows carry no control');
                self::assertGreaterThanOrEqual(25, $added, 'The added rows carry no control');
            } else {
                self::assertSame(0, $controls + $added, 'A control while applause and comments are off');
            }
            self::ensureKernelShutdown();
        }

        [$boardOff, $rowsOff, $boardOn, $rowsOn] = $measured;
        self::assertSame($boardOff + 2, $boardOn, 'The board reads applause and comments once each');
        self::assertSame($rowsOff + 2, $rowsOn, 'The "Show more" answer reads applause and comments once each');
    }

    public function testTheRecentActivityPageReadsTheFootersOnceEach(): void
    {
        foreach ([null, PlayerFixture::PLAYER_WITH_FAVORITES] as $viewerId) {
            $off = $this->measureRecentActivity(false, $viewerId);
            $on = $this->measureRecentActivity(true, $viewerId);
            self::assertSame($off + 2, $on, ($viewerId ?? 'guest') . ': the page reads applause and comments once each');
        }
    }

    private function measureRecentActivity(bool $social, null|string $viewerId): int
    {
        $browser = $this->client($social, $viewerId);
        $browser->request('GET', '/en/recent-activity');
        $this->startCountingQueries($browser);
        $page = $browser->request('GET', '/en/recent-activity');
        self::assertResponseIsSuccessful();
        $footers = $page->filter('.ra-post-footer');

        if ($social) {
            self::assertGreaterThan(1, $footers->count(), 'One footer only - the budget would not catch one statement per row');
            // A guest's sign-in comes back to the page, never to the component's endpoint
            $signIn = $footers->filter('a.rx-clap')->first();

            if ($signIn->count() > 0) {
                self::assertStringContainsString('return=/en/recent-activity', (string) $signIn->attr('href'));
            }
        } else {
            self::assertCount(0, $footers);
        }

        $count = $this->queryCount($browser);
        self::ensureKernelShutdown();

        return $count;
    }

    private function client(bool $social, null|string $viewerId): KernelBrowser
    {
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', $social);
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', $social);
        self::ensureKernelShutdown();
        $browser = self::createClient();

        if ($viewerId !== null) {
            TestingLogin::asPlayer($browser, $viewerId);
        }

        return $browser;
    }
}
