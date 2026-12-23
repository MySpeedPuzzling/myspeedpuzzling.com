<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use SpeedPuzzling\Web\Component\PlayerStatistics;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The statistics page's component (docs/features/player-statistics.md): what a member sees, what a free viewer sees,
 * and that the members' filters never reach a free viewer's numbers.
 */
final class PlayerStatisticsTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testMemberSeesEverySectionAndCanFilter(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->statistics($client, PlayerFixture::PLAYER_REGULAR);
        $html = $component->render()->toString();

        self::assertStringContainsString('data-testid="statistics-tiles"', $html);
        self::assertStringContainsString('data-controller="statistics-activity"', $html);
        self::assertStringContainsString('id="pstats-filters-modal"', $html);
        self::assertStringContainsString('data-testid="statistics-filters"', $html);
        self::assertStringNotContainsString('data-testid="statistics-upsell"', $html);
        $solvesBefore = $this->solvesTile($html);

        $component->set('firstTries', '1');
        self::assertSame(200, $component->response()->getStatusCode());
        $filtered = $component->render()->toString();

        // The filter is shown as a pill, and the numbers answer it
        self::assertStringContainsString('1st tries only', $filtered);
        self::assertLessThanOrEqual($solvesBefore, $this->solvesTile($filtered));
    }

    public function testMemberPicksOwnDatesOneByOne(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->statistics($client, PlayerFixture::PLAYER_REGULAR);

        // Each date input is a request of its own: the first one waits for the second
        $component->set('from', '2025-01-01');
        $waiting = $component->component();
        self::assertInstanceOf(PlayerStatistics::class, $waiting);
        self::assertSame('2025-01-01', $waiting->from);
        self::assertNull($waiting->to);

        $component->set('to', '2025-12-31');
        $range = $component->component();
        self::assertInstanceOf(PlayerStatistics::class, $range);
        self::assertSame('2025-01-01', $range->from);
        self::assertSame('2025-12-31', $range->to);
        self::assertNull($range->showAll);
        self::assertSame(200, $component->response()->getStatusCode());
    }

    public function testFreeViewerGetsCountsAndAMadeUpPreviewOnly(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $component = $this->statistics($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $html = $component->render()->toString();

        self::assertStringContainsString('data-testid="statistics-tiles"', $html);
        self::assertStringContainsString('data-testid="statistics-upsell"', $html);
        self::assertStringContainsString('data-testid="statistics-filters-locked"', $html);

        // None of the members' data is in the page: no chart data, no filter sheet, no personal bests
        self::assertStringNotContainsString('data-statistics-activity-data-value', $html);
        self::assertStringNotContainsString('id="pstats-filters-modal"', $html);
        self::assertStringNotContainsString('pstats-best__time', $html);

        // The shape above the list of what members see holds no text and no number
        self::assertSame('', trim($component->render()->crawler()->filter('[data-testid="statistics-upsell"] .members-glass__shape[aria-hidden="true"]')->text()));
    }

    public function testFreeViewersFiltersAreStripped(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $component = $this->statistics($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $solves = $this->solvesTile($component->render()->toString());

        // A hand-made URL with members' filters: the free page ignores them and says so in its props (its URL)
        $component->set('firstTries', '1');
        $component->set('brands', ['No Such Brand']);
        $html = $component->render()->toString();

        self::assertSame($solves, $this->solvesTile($html));
        self::assertStringNotContainsString('No Such Brand', $html);
    }

    public function testRelaxSolvesAreCountedAndExplained(): void
    {
        // A relax solve of PUZZLE_1000_02 next to PLAYER_REGULAR's timed solves of it
        $client = self::createClient();
        $this->seedRelaxSolve(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_1000_02);
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $html = $this->statistics($client, PlayerFixture::PLAYER_REGULAR)->render()->toString();

        // Timed / relax split under "Puzzles solved", the note under "Time puzzling"
        self::assertStringContainsString('data-testid="timed-relax-split"', $html);
        self::assertStringContainsString('1 relax', $html);
        self::assertStringContainsString('data-testid="time-relax-note"', $html);
    }

    public function testPeriodSwitchAndStepper(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $now = TestClock::now();
        $component = $this->createLiveComponent('PlayerStatistics', [
            'playerId' => PlayerFixture::PLAYER_REGULAR,
            'year' => (int) $now->format('Y'),
            'month' => (int) $now->format('n'),
        ], $client);
        $component->setRouteLocale('en');

        $component->call('showPeriod', ['kind' => 'year']);
        self::assertStringContainsString('<span>' . $now->format('Y') . '</span>', $component->render()->toString());

        $component->call('step', ['direction' => -1]);
        self::assertStringContainsString('<span>' . ((int) $now->format('Y') - 1) . '</span>', $component->render()->toString());

        $component->call('showPeriod', ['kind' => 'all']);
        // All time reads from the first result's month: "Since August 2026"
        self::assertMatchesRegularExpression('~<span>Since [A-Z][a-z]+ \d{4}</span>~', $component->render()->toString());
    }

    public function testAFilterMatchingNothingKeepsTheScopeChipsAndOffersClearing(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->statistics($client, PlayerFixture::PLAYER_REGULAR);
        $before = $component->render()->toString();
        $chipsBefore = substr_count($before, 'data-testid="scope-');

        // No brand of that name: nothing matches
        $component->set('brands', ['No such brand']);
        $html = $component->render()->toString();

        self::assertStringContainsString('Nothing matches these filters in this period.', $html);
        self::assertStringContainsString('data-testid="statistics-empty-clear"', $html);
        self::assertSame($chipsBefore, substr_count($html, 'data-testid="scope-'));
    }

    private function statistics(KernelBrowser $client, string $playerId): TestLiveComponent
    {
        $component = $this->createLiveComponent('PlayerStatistics', [
            'playerId' => $playerId,
            'showAll' => true,
        ], $client);
        $component->setRouteLocale('en');

        return $component;
    }

    private function solvesTile(string $html): int
    {
        self::assertSame(1, preg_match('~Puzzles solved</span>\s*<span class="pstats-tile__value">([\d,]+)</span>~', $html, $match));

        return (int) str_replace(',', '', $match[1]);
    }

    private function seedRelaxSolve(string $playerId, string $puzzleId): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->find(Player::class, $playerId);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($player);
        self::assertNotNull($puzzle);

        $now = TestClock::now()->modify('-2 days');

        $entityManager->persist(new PuzzleSolvingTime(
            id: Uuid::uuid7(),
            secondsToSolve: null,
            player: $player,
            puzzle: $puzzle,
            trackedAt: $now,
            verified: false,
            team: null,
            finishedAt: $now,
            comment: null,
            finishedPuzzlePhoto: null,
            firstAttempt: false,
            unboxed: false,
        ));
        $entityManager->flush();
        $entityManager->clear();
    }
}
