<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The MSP Rating history on the pages (docs/features/msp-rating-history.md): the ladder's movement and "This week",
 * the header's window chip, the header chip's arrow and the profile's lazy rating block.
 */
final class MspRatingHistoryPagesTest extends WebTestCase
{
    public function testTheLadderShowsTheMovementThisWeekAndItsWindow(): void
    {
        $browser = $this->browser('2026-06-21 12:00');
        $this->world();

        $crawler = $browser->request('GET', '/en/msp-rating');

        self::assertResponseIsSuccessful();
        // Admin #3 -> #1, Regular #2 -> #3, With stripe #1 -> #2, With favorites new
        self::assertCount(1, $crawler->filter('.lb-move.lb-move-up'));
        self::assertCount(2, $crawler->filter('.lb-move.lb-move-down'));
        self::assertCount(1, $crawler->filter('.lb-move.lb-move-new'));
        self::assertSame("▲\u{a0}2", trim($crawler->filter('.lb-move.lb-move-up [aria-hidden="true"]')->text()));
        // A tap anywhere on a row opens the rating card, the name has no card of its own
        $rows = $crawler->filter('body[data-controller~="players-card"] tr.lb-row-card[data-player-card]');
        self::assertCount(4, $rows);
        self::assertStringContainsString('/en/msp-rating/card/', (string) $rows->first()->attr('data-player-card'));
        self::assertNull($crawler->filter('a.lb-name')->first()->attr('data-player-card'));
        // The skill tier is the icon after the name (a lock for a guest); under the rating only its change
        self::assertCount(4, $rows->filter('.board-who .rank-icon'));
        self::assertSameSize($rows->filter('.lb-move-points'), $rows->filter('.lb-value-secondary'));
        // This week: the climber and the new entry
        self::assertCount(2, $crawler->filter('.msp-this-week-tile'));
        // The rating is all-time (the last 24 months) - no season line on it any more
        self::assertStringContainsString('Last 24 months', $crawler->filter('.msp-head .page-head-facts')->text());
        self::assertCount(0, $crawler->filter('.msp-season'));
    }

    public function testTheViewersOwnMoveIsOnThePositionLine(): void
    {
        $browser = $this->browser('2026-06-21 12:00', PlayerFixture::PLAYER_ADMIN);
        $this->world();

        $crawler = $browser->request('GET', '/en/msp-rating');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('▲ 2 places since', $crawler->filter('[data-testid="lb-position"]')->text());
    }

    public function testTheProfileHeaderChipAndTheLazyBlock(): void
    {
        $browser = $this->browser('2026-06-21 12:00');
        $this->world();

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_ADMIN);

        self::assertResponseIsSuccessful();
        self::assertSame("▲\u{a0}2", trim($crawler->filter('.player-chip-competition .player-chip-move [aria-hidden="true"]')->first()->text()));
        self::assertCount(1, $crawler->filter('turbo-frame#msp-rating-history[loading="lazy"]'));

        // Off the ladder: neither the arrow nor the block
        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE);
        self::assertCount(0, $crawler->filter('turbo-frame#msp-rating-history'));
    }

    public function testTheCardSaysWhatCountsWithoutSecretPuzzlesOrTheDifficultyForAGuest(): void
    {
        $browser = $this->browser('2026-06-21 12:00');
        $this->world();
        $this->whatCountsEntries();

        $crawler = $browser->request('GET', '/en/msp-rating/card/' . PlayerFixture::PLAYER_ADMIN);

        self::assertResponseIsSuccessful();
        $whatCounts = $crawler->filter('[data-testid="msp-what-counts"]');
        self::assertCount(1, $whatCounts);
        // 4 results of 3 puzzles counted (one secret, not listed), the one outside the counted 100 not at all
        self::assertSame('3 puzzles count in this rating', trim($whatCounts->filter('summary')->text()));
        $rows = $whatCounts->filter('[data-testid="msp-what-counts-list"] > li');
        self::assertCount(3, $rows);
        // Strongest first
        self::assertStringContainsString('/en/puzzle/' . PuzzleFixture::PUZZLE_500_02, (string) $rows->first()->filter('a')->attr('href'));
        self::assertStringContainsString('Best time', $rows->first()->text());
        self::assertStringContainsString('faster than 87 %', $rows->first()->text());
        self::assertStringContainsString('and 1 more', $whatCounts->filter('.msp-what-counts-foot')->text());
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_500_04, $whatCounts->html());
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_500_03, $whatCounts->html());
        // Difficulty is the members'
        self::assertStringNotContainsString('for difficulty', $whatCounts->text());

        // The profile's block says it in results, over the same list
        $block = $browser->request('GET', '/en/msp-rating/card/' . PlayerFixture::PLAYER_ADMIN, server: ['HTTP_TURBO_FRAME' => 'msp-rating-history'])->filter('[data-testid="msp-what-counts"]');
        self::assertSame('4 results', $block->filter('.fold-count')->text());
        self::assertCount(3, $block->filter('[data-testid="msp-what-counts-list"] > li'));
    }

    public function testAMemberSeesTheDifficultyBonusOfEachPuzzleThatCounts(): void
    {
        $browser = $this->browser('2026-06-21 12:00', PlayerFixture::PLAYER_WITH_STRIPE);
        $this->world();
        $this->whatCountsEntries();

        $crawler = $browser->request('GET', '/en/msp-rating/card/' . PlayerFixture::PLAYER_ADMIN);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('+12 % for difficulty', $crawler->filter('[data-testid="msp-what-counts-list"] > li')->first()->text());
    }

    public function testAPictureKeptSecretForNowIsNotShownInWhatCounts(): void
    {
        $browser = $this->browser('2026-06-21 12:00');
        $this->world();
        $this->whatCountsEntries();
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $picture = function (string $until) use ($browser, $connection): string {
            $connection->executeStatement(
                "UPDATE puzzle SET image = 'kept-secret-box.webp', image_ratio = 1.4, hide_image_until = :until WHERE id = :puzzle",
                ['until' => $until, 'puzzle' => PuzzleFixture::PUZZLE_500_02],
            );
            $row = $browser->request('GET', '/en/msp-rating/card/' . PlayerFixture::PLAYER_ADMIN)->filter('[data-testid="msp-what-counts-list"] > li')->first();
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('/en/puzzle/' . PuzzleFixture::PUZZLE_500_02, (string) $row->filter('a')->attr('href'));

            return $row->html();
        };

        self::assertStringNotContainsString('kept-secret-box', $picture('2026-07-01 10:00'));
        self::assertStringContainsString('kept-secret-box', $picture('2026-06-20 10:00'));
    }

    /**
     * Beside world()'s first try on PUZZLE_500_01: its best time, a stronger one on another puzzle, an entry outside the counted ones and one on a
     * puzzle a competition keeps secret
     */
    private function whatCountsEntries(): void
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        foreach (
            [
            [PuzzleFixture::PUZZLE_500_01, 'best_time', 0.6, 1.0, 0.8, true],
            [PuzzleFixture::PUZZLE_500_02, 'best_time', 0.874, 1.12, 1.2, true],
            [PuzzleFixture::PUZZLE_500_03, 'first_attempt', 0.5, 1.0, 0.3, false],
            [PuzzleFixture::PUZZLE_500_04, 'first_attempt', 0.99, 1.3, 1.5, true],
            ] as [$puzzleId, $portfolio, $percentile, $weight, $points, $inTop]
        ) {
            $connection->executeStatement(
                "INSERT INTO player_rating_entry (player_id, pieces_count, puzzle_id, portfolio, seconds, solved_at, percentile, difficulty_weight, decay, points, in_top, computed_at)
                 VALUES (:player, 500, :puzzle, :portfolio, 2400, '2026-06-10', :percentile, :weight, 1.0, :points, :inTop, " . TestClock::SQL_NOW . ')',
                ['player' => PlayerFixture::PLAYER_ADMIN, 'puzzle' => $puzzleId, 'portfolio' => $portfolio, 'percentile' => $percentile, 'weight' => $weight, 'points' => $points, 'inTop' => $inTop],
                ['inTop' => ParameterType::BOOLEAN],
            );
        }

        // A competition keeps PUZZLE_500_04 secret until its round starts
        $connection->executeStatement(
            "UPDATE puzzle SET hide_until = '2026-07-01 10:00', approved = false WHERE id = :puzzle",
            ['puzzle' => PuzzleFixture::PUZZLE_500_04],
        );
    }

    private function browser(string $now, null|string $viewerId = null): KernelBrowser
    {
        $browser = self::createClient();
        self::getContainer()->set(ClockInterface::class, new MockClock(new DateTimeImmutable($now, new DateTimeZone('UTC'))));

        if ($viewerId !== null) {
            TestingLogin::asPlayer($browser, $viewerId);
        }

        return $browser;
    }

    /**
     * Today: Admin 1.6 (#1), With stripe 1.5 (#2), Regular 1.4 (#3), With favorites 1.0 (#4).
     * Stored days 7-20 Jun: With stripe 1.55 (#1), Regular 1.45 (#2), Admin 1.3 (#3) - Admin logged a new result since.
     */
    private function world(): void
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        foreach ([PlayerFixture::PLAYER_ADMIN => 1.6, PlayerFixture::PLAYER_WITH_STRIPE => 1.5, PlayerFixture::PLAYER_REGULAR => 1.4, PlayerFixture::PLAYER_WITH_FAVORITES => 1.0] as $playerId => $rating) {
            $connection->executeStatement(
                'INSERT INTO player_elo (id, player_id, pieces_count, elo_rating, computed_at) VALUES (:id, :player, 500, :rating, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'rating' => $rating],
            );
        }

        for ($day = 7; $day <= 20; $day++) {
            foreach ([PlayerFixture::PLAYER_WITH_STRIPE => [1.55, 1], PlayerFixture::PLAYER_REGULAR => [1.45, 2], PlayerFixture::PLAYER_ADMIN => [1.3, 3]] as $playerId => [$rating, $place]) {
                $connection->executeStatement(
                    'INSERT INTO player_rating_snapshot (id, player_id, pieces_count, snapshot_date, elo_rating, elo_rank, computed_at) VALUES (gen_random_uuid(), :player, 500, :day, :rating, :place, ' . TestClock::SQL_NOW . ')',
                    ['player' => $playerId, 'day' => sprintf('2026-06-%02d', $day), 'rating' => $rating, 'place' => $place],
                );
            }
        }

        $connection->executeStatement(
            "INSERT INTO player_rating_entry (player_id, pieces_count, puzzle_id, portfolio, seconds, solved_at, percentile, difficulty_weight, decay, points, in_top, computed_at)
             VALUES (:player, 500, :puzzle, 'first_attempt', 3000, '2026-06-18', 90.0, 1.0, 1.0, 0.9, true, " . TestClock::SQL_NOW . ")",
            ['player' => PlayerFixture::PLAYER_ADMIN, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
        );
    }
}
