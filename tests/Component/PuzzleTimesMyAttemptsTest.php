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
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class PuzzleTimesMyAttemptsTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testCardShowsNewPersonalBestWhenLatestEqualsFastest(): void
    {
        // PLAYER_REGULAR has 3 solo attempts on PUZZLE_500_02:
        //   - 2200s, 20 days ago (first)
        //   - 1900s, 15 days ago
        //   - 1700s, 10 days ago (latest AND fastest -> PB)
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $component = $this->createLiveComponent('PuzzleTimes', [
            'puzzleId' => PuzzleFixture::PUZZLE_500_02,
            'piecesCount' => 500,
        ], $client);
        $component->setRouteLocale('en');

        $html = $component->render()->toString();

        // The latest is the best: its time stands once, above
        $card = new Crawler($html)->filter('[data-testid="puzzle-me"]');
        self::assertStringContainsString('00:28:20', $card->filter('[data-testid="my-best"]')->text());
        self::assertMatchesRegularExpression('/^latest \d{1,2} \w+/', $card->filter('[data-testid="my-latest"]')->text());
        self::assertStringNotContainsString('00:28:20', $card->filter('[data-testid="my-latest"]')->text());
        // Only a gap is written short
        self::assertStringContainsString('−3:20', $card->filter('.attempts-history-list')->text());
        self::assertStringContainsString('All my times (3)', $html);
        self::assertStringContainsString('Jump to me', $html);
        self::assertStringContainsString('leaderboard-row-', $html);
    }

    public function testASingleTimeIsSaidOnceAndOpensForItsDayAndPencil(): void
    {
        // PLAYER_WITH_STRIPE has exactly one solo attempt on PUZZLE_500_01
        // (registered as TIME_05 in fixtures).
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->createLiveComponent('PuzzleTimes', [
            'puzzleId' => PuzzleFixture::PUZZLE_500_01,
            'piecesCount' => 500,
        ], $client);
        $component->setRouteLocale('en');

        $html = $component->render()->toString();

        self::assertStringNotContainsString('All my times', $html);
        self::assertStringNotContainsString('latest ', $html);
        $card = new Crawler($html)->filter('[data-testid="puzzle-me"]');
        self::assertSame('My time', $card->filter('.fold-title')->text());
        self::assertSame(1, substr_count($card->filter('[data-testid="my-best"]')->text(), '00:35:00'));
        self::assertCount(1, $card->filter('.fold-body a[href^="/en/edit-time/"]'));
    }

    public function testCardShowsLastAndFastestWhenLatestIsNotPersonalBest(): void
    {
        // PLAYER_REGULAR has 2 timed solo attempts on PUZZLE_1000_02 and one relax solve:
        //   - 3950s (TIME_29), 16 days ago  (fastest)
        //   - 4500s (TIME_19), 4 days ago   (latest, slower than fastest)
        //   - relax, no time, no date (TIME_46_RELAX_NO_FINISHED_AT)
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $component = $this->createLiveComponent('PuzzleTimes', [
            'puzzleId' => PuzzleFixture::PUZZLE_1000_02,
            'piecesCount' => 1000,
        ], $client);
        $component->setRouteLocale('en');

        $html = $component->render()->toString();

        self::assertStringContainsString('latest 01:15:00', $html);
        self::assertStringContainsString('Your best', $html);

        // The relax solve is among the attempts, never the latest or the best time
        self::assertStringContainsString('All my results (3)', $html);
        self::assertSame(1, substr_count($html, 'data-testid="my-relax-attempt"'));
    }

    public function testRelaxOnlyPlayerSeesTheirRelaxSolve(): void
    {
        $client = self::createClient();
        // PLAYER_WITH_STRIPE has no result of PUZZLE_500_05, other players have timed solo results there
        $timeId = $this->seedRelaxSolve(PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::PUZZLE_500_05);
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->createLiveComponent('PuzzleTimes', [
            'puzzleId' => PuzzleFixture::PUZZLE_500_05,
            'piecesCount' => 500,
        ], $client);
        $component->setRouteLocale('en');

        $html = $component->render()->toString();

        self::assertStringContainsString('data-testid="my-relax-summary"', $html);
        self::assertStringContainsString('Relax · no time', $html);
        self::assertStringContainsString($timeId, $html, 'the edit button opens the relax result');
        self::assertStringNotContainsString('All my', $html);
        self::assertStringNotContainsString('Your best', $html);
    }

    /**
     * PUZZLE_1000_01: PLAYER_REGULAR (no membership) has the pair TIME_12 (01:00:00) and nothing in Solo
     */
    public function testAResultWithOthersOnlyIsSaidInSoloAndLeadsToItsTab(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        $component = $this->createLiveComponent('PuzzleTimes', [
            'puzzleId' => PuzzleFixture::PUZZLE_1000_01,
            'piecesCount' => 1000,
        ], $client);
        $component->setRouteLocale('en');

        $line = new Crawler($component->render()->toString())->filter('[data-testid="puzzle-me"] [data-testid="my-result-with-others"]');
        self::assertSame('Your result In a pair · 01:00:00, show pairs', $line->text());
        self::assertSame('duo', $line->filter('button')->attr('data-live-category-param'));

        $component->call('changeResultsCategory', ['category' => 'duo']);
        $pair = new Crawler($component->render()->toString());
        self::assertCount(0, $pair->filter('[data-testid="my-result-with-others"]'));
        self::assertStringContainsString('01:00:00', $pair->filter('[data-testid="my-best"]')->text());

        // Without a membership the card goes first with it, as with a time in Solo: something of one's own is there to show
        $page = $client->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_01);
        self::assertCount(1, $page->filter('[data-testid="puzzle-me"].puzzle-me--locked:not(.puzzle-after-list) [data-testid="my-result-with-others"]'));
        self::assertCount(0, $page->filter('.puzzle-everybody--leads'));

        // A result in Solo, even without a time: that one is said
        $component->call('changeResultsCategory', ['category' => 'solo']);
        $this->seedRelaxSolve(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_1000_01);
        $solo = new Crawler($component->refresh()->render()->toString());
        self::assertCount(1, $solo->filter('[data-testid="my-relax-summary"]'));
        self::assertCount(0, $solo->filter('[data-testid="my-result-with-others"]'));
    }

    private function seedRelaxSolve(string $playerId, string $puzzleId): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->find(Player::class, $playerId);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($player);
        self::assertNotNull($puzzle);

        $id = Uuid::uuid7();
        $now = TestClock::now()->modify('-2 days');

        $entityManager->persist(new PuzzleSolvingTime(
            id: $id,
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

        return $id->toString();
    }

    public function testCardHiddenForLoggedOutVisitor(): void
    {
        $client = self::createClient();

        $component = $this->createLiveComponent('PuzzleTimes', [
            'puzzleId' => PuzzleFixture::PUZZLE_500_02,
            'piecesCount' => 500,
        ], $client);
        $component->setRouteLocale('en');

        $html = $component->render()->toString();

        self::assertStringNotContainsString('data-testid="my-latest"', $html);
        self::assertStringNotContainsString('All my times', $html);
        self::assertStringNotContainsString('Jump to me', $html);
    }
}
