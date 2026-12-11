<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The puzzle page costs a fixed number of statements, measured on the high-frequency series foundation commit before
 * "Used at" became round lines (docs/features/events-page/high-frequency-series-plan.md, WS-D) and pinned exactly - a
 * higher number is a bug to explain, not a new number. The second request is counted (the first warms the caches).
 */
final class PuzzleDetailQueryBudgetTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    /**
     * The fourth number: with applause and comments on (FEED_REACTIONS + FEED_COMMENTS, production since 2026-12-11) - the
     * leaderboard's compact control (docs/features/home-feed/phase-3-reactions-share.md "Everywhere"): + 1 applause
     * statement and + 1 comments statement for all the rows on screen, nothing on a puzzle without results
     *
     * @return iterable<string, array{string, null|string, int, int}>
     */
    public static function providePages(): iterable
    {
        // Measured on the foundation commit 387125b6 (2026-10-09): "Used at" rides on the summary statement, so a puzzle
        // used at three events costs what a puzzle used nowhere costs
        // - since 2026-12-04 the pending-proposal check, signed-in viewers only (guests are not shown the badge)
        // + 1 since 2026-12-07 in every case: the count of the "N player photos" link (docs/features/result-photos.md
        // "As built: phase 3" - the photos are on a page of their own; the leaderboard's cameras ride on its statements)
        yield 'puzzle used at events, guest' => [PuzzleFixture::PUZZLE_500_01, null, 13, 15];
        // + the signed-in overhead, the viewer's statuses and collections, and since the XP launch the XP estimate's
        // count of the viewer's solves of this puzzle (the repeat discount; its opt-out rides on the profile row)
        // + since 2026-11-23 the "Help improve this puzzle" hint (one primary-key lookup, signed-in viewers only)
        yield 'puzzle used at events, player' => [PuzzleFixture::PUZZLE_500_01, PlayerFixture::PLAYER_REGULAR, 21, 23];
        // + the member's insights (difficulty tiers, the personal estimate); - 2 since the Insights launch (2026-12-10):
        // the estimate card's one statement (+ its collection rank) replaced GetPlayerPrediction's statements
        // (docs/features/insights/estimates.md "Cost")
        yield 'puzzle used at events, member' => [PuzzleFixture::PUZZLE_500_01, PlayerFixture::PLAYER_WITH_STRIPE, 23, 25];
        yield 'puzzle used nowhere, guest' => [PuzzleFixture::PUZZLE_4000, null, 13, 13];
        yield 'puzzle used nowhere, player' => [PuzzleFixture::PUZZLE_4000, PlayerFixture::PLAYER_REGULAR, 21, 21];
    }

    #[DataProvider('providePages')]
    public function testThePageCost(string $puzzleId, null|string $playerId, int $statements, int $withSocial): void
    {
        foreach ([[false, $statements], [true, $withSocial]] as [$social, $expected]) {
            $this->overrideFeatureFlagEnv('FEED_REACTIONS', $social);
            $this->overrideFeatureFlagEnv('FEED_COMMENTS', $social);
            self::ensureKernelShutdown();
            $browser = self::createClient();

            if ($playerId !== null) {
                TestingLogin::asPlayer($browser, $playerId);
            }

            self::assertSame($expected, $this->measure($browser, '/en/puzzle/' . $puzzleId), ($playerId ?? 'guest') . ' ' . $puzzleId . ($social ? ', applause + comments on' : ''));
        }
    }

    private function measure(KernelBrowser $browser, string $url): int
    {
        $browser->request('GET', $url);
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $this->queryCount($browser);
    }
}
