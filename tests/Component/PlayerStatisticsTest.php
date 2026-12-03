<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class PlayerStatisticsTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testFirstTryToggleChangesData(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $testComponent = $this->createLiveComponent('PlayerStatistics', [
            'playerId' => PlayerFixture::PLAYER_REGULAR,
            'dateFrom' => TestClock::now()->modify('-60 days'),
            'dateTo' => TestClock::now()->modify('+1 day'),
            'streakOptedOut' => false,
        ], $client);

        $testComponent->setRouteLocale('en');

        // Initial render - should show statistics and toggle
        $rendered = $testComponent->render();
        $html = $rendered->toString();
        $this->assertStringContainsString('only-first-attempt', $html);

        // Toggle first try filter
        $testComponent->set('onlyFirstTries', true);
        $response = $testComponent->response();
        $this->assertSame(200, $response->getStatusCode());

        $rendered = $testComponent->render();
        $filteredHtml = $rendered->toString();

        // The checkbox should now be checked
        $this->assertStringContainsString('checked', $filteredHtml);
    }

    public function testRelaxSolvesAreCountedAndExplained(): void
    {
        // A relax solve of PUZZLE_1000_02 next to PLAYER_REGULAR's two timed solves of it (TIME_46, also relax, has no
        // date and is in no period)
        $client = self::createClient();
        $this->seedRelaxSolve(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_1000_02);
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $testComponent = $this->createLiveComponent('PlayerStatistics', [
            'playerId' => PlayerFixture::PLAYER_REGULAR,
            'dateFrom' => TestClock::now()->modify('-60 days'),
            'dateTo' => TestClock::now()->modify('+1 day'),
            'streakOptedOut' => false,
        ], $client);
        $testComponent->setRouteLocale('en');

        $html = $testComponent->render()->toString();

        // Timed / relax split under "Puzzle solved", the note under "Time spent solving", and the 1000 pieces card
        self::assertStringContainsString('data-testid="timed-relax-split"', $html);
        self::assertStringContainsString('1 relax', $html);
        self::assertStringContainsString('data-testid="time-relax-note"', $html);
        self::assertStringContainsString('+ 1 relax (no time)', $html);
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
