<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\SaveHiddenResult;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenUntil;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The puzzle page costs a fixed number of statements, measured on the high-frequency series foundation commit before
 * "Used at" became round lines (docs/features/events-page/high-frequency-series-plan.md, WS-D) and pinned exactly - a
 * higher number is a bug to explain, not a new number. The second request is counted (the first warms the caches).
 */
final class PuzzleDetailQueryBudgetTest extends WebTestCase
{
    use ComparisonSeeding;
    use QueryCountAssertions;

    /**
     * Since 2026-12-11 + 2 on a puzzle with results: the leaderboard's compact applause + comments control
     * (docs/features/home-feed/phase-3-reactions-share.md "Everywhere") - one applause statement and one comments
     * statement for all the rows on screen, nothing on a puzzle without results
     *
     * @return iterable<string, array{string, null|string, int}>
     */
    public static function providePages(): iterable
    {
        // Measured on the foundation commit 387125b6 (2026-10-09): "Used at" rides on the summary statement, so a puzzle
        // used at three events costs what a puzzle used nowhere costs
        // - since 2026-12-04 the pending-proposal check, signed-in viewers only (guests are not shown the badge)
        // + 1 since 2026-12-07 in every case: the count of the "N player photos" link (docs/features/result-photos.md
        // "As built: phase 3" - the photos are on a page of their own; the leaderboard's cameras ride on its statements)
        // + 1 since 2026-12-22 in every case: the other puzzles of its box (docs/features/multi-box/README.md) - one
        // statement whether the puzzle is in no box or in two (PuzzleBoxStripTest)
        yield 'puzzle used at events, guest' => [PuzzleFixture::PUZZLE_500_01, null, 16];
        // + the signed-in overhead, the viewer's statuses and collections, and since the XP launch the XP estimate's
        // count of the viewer's solves of this puzzle (the repeat discount; its opt-out rides on the profile row)
        // + since 2026-11-23 the hint of what the puzzle misses (one primary-key lookup, signed-in viewers only)
        // + since 2026-12-11 the Puzzled 2026 menu row's solve check (PuzzledStoryAvailability, every signed-in page)
        // - 1 since 2026-12-26 while a suggestion for the puzzle waits: nothing is asked then
        yield 'puzzle used at events, player' => [PuzzleFixture::PUZZLE_500_01, PlayerFixture::PLAYER_REGULAR, 23];
        // + the member's insights (difficulty tiers, the personal estimate); - 2 since the Insights launch (2026-12-10):
        // the estimate card's one statement (+ its collection rank) replaced GetPlayerPrediction's statements
        // (docs/features/insights/estimates.md "Cost")
        yield 'puzzle used at events, member' => [PuzzleFixture::PUZZLE_500_01, PlayerFixture::PLAYER_WITH_STRIPE, 25];
        yield 'puzzle used nowhere, guest' => [PuzzleFixture::PUZZLE_4000, null, 14];
        yield 'puzzle used nowhere, player' => [PuzzleFixture::PUZZLE_4000, PlayerFixture::PLAYER_REGULAR, 22];
    }

    #[DataProvider('providePages')]
    public function testThePageCost(string $puzzleId, null|string $playerId, int $statements): void
    {
        $browser = self::createClient();

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }

        self::assertSame($statements, $this->measure($browser, '/en/puzzle/' . $puzzleId), ($playerId ?? 'guest') . ' ' . $puzzleId);
    }

    /**
     * "My attempts" with a result not shown yet (docs/features/hidden-results.md §17): the cases above are every viewer
     * without a waiting row (their profile row's EXISTS says no - no statement), a viewer with one pays exactly one
     * statement more (their rows of this puzzle, over the puzzle_id index)
     */
    public function testAWaitingResultCostsOneStatementOnlyForItsOwner(): void
    {
        $browser = self::createClient();
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;
        $this->viewAs($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $otherBefore = $this->measure($browser, $url);
        $this->viewAs($browser, PlayerFixture::PLAYER_REGULAR);
        $ownerBefore = $this->measure($browser, $url);

        $now = self::getContainer()->get(ClockInterface::class)->now();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SaveHiddenResult(
            hiddenResultId: Uuid::uuid7(),
            playerId: PlayerFixture::PLAYER_REGULAR,
            puzzleId: PuzzleFixture::PUZZLE_500_01,
            hiddenUntil: HiddenUntil::at($now->modify('+2 days'), 'Europe/Prague', $now),
            payload: new HiddenResultPayload(kind: HiddenResultKind::Finished, time: '00:59:00', comment: null, groupPlayers: [], finishedAt: null),
        ));

        self::assertSame($ownerBefore + 1, $this->measure($browser, $url), 'the owner of a waiting result of this puzzle: one statement');

        // Another player of the same page still pays nothing for it
        $this->viewAs($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame($otherBefore, $this->measure($browser, $url), 'a player without a waiting result');
    }

    /**
     * An own time that waits for verification is a line in the viewer's card (docs/features/puzzle-page.md "My card first"):
     * their statuses, read anyway, tell that there is one, so one statement for them and none for anybody else
     */
    public function testAnOwnTimeThatWaitsForVerificationCostsOneStatementOnlyForItsOwner(): void
    {
        $browser = self::createClient();
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;
        $this->viewAs($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $otherBefore = $this->measure($browser, $url);
        $this->viewAs($browser, PlayerFixture::PLAYER_REGULAR);
        $ownerBefore = $this->measure($browser, $url);

        $this->seedTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, 61, new DateTimeImmutable('2025-03-01'), suspicious: true);

        self::assertSame($ownerBefore + 1, $this->measure($browser, $url), 'the owner of the time');

        $this->viewAs($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame($otherBefore, $this->measure($browser, $url), 'another player');
    }

    private function viewAs(KernelBrowser $browser, string $playerId): void
    {
        $browser->getCookieJar()->clear();
        $browser->restart();
        TestingLogin::asPlayer($browser, $playerId);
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
