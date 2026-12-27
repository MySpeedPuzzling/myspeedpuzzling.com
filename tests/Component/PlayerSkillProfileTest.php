<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerSkillCalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The skill tier card on Statistics while there is no tier: the puzzles are counted right now, the tier comes with the batch
 * every 15 minutes. With enough puzzles the number is not the reason any more - never "11 / 10" with a full bar.
 */
final class PlayerSkillProfileTest extends WebTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;

    public function testEnoughPuzzlesWithoutATierSayWhenItComes(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM player_skill');
        $this->countingPuzzles($database, PlayerSkillCalculator::MINIMUM_QUALIFYING_PUZZLES - 1);

        TestingLogin::asPlayer($browser, self::MEMBER);
        self::assertSame('9 / 10', trim($this->card($browser->request('GET', '/en/player-statistics/' . self::PLAYER))->filter('.progress-line__number')->text()));

        $this->countingPuzzles($database, 2);
        self::assertSame(11, self::getContainer()->get(PlayerSkillCalculator::class)->qualifyingPuzzlesCount(self::PLAYER, 500), 'the batch would count them too');

        $card = $this->card($browser->request('GET', '/en/player-statistics/' . self::PLAYER));
        self::assertCount(0, $card->filter('.progress-line'));
        self::assertSame('The skill tier shows up within 15 minutes', trim($card->filter('[data-testid="skill-tier-soon"]')->text()));

        TestingLogin::asPlayer($browser, self::MEMBER);
        $database->executeStatement('UPDATE puzzle_solving_time SET player_id = :member WHERE player_id = :player', ['member' => self::MEMBER, 'player' => self::PLAYER]);
        $card = $this->card($browser->request('GET', '/en/player-statistics/' . self::MEMBER));
        self::assertSame('Your skill tier shows up within 15 minutes', trim($card->filter('[data-testid="skill-tier-soon"]')->text()));
    }

    private function card(Crawler $page): Crawler
    {
        self::assertResponseIsSuccessful();
        $card = $page->filter('#how-fast .card')->reduce(static fn (Crawler $card): bool => str_contains($card->text(), 'Skill tier'));
        self::assertCount(1, $card);

        return $card;
    }

    /**
     * New puzzles of 500 pieces with a settled difficulty and twenty first tries, the player's among them
     */
    private function countingPuzzles(Connection $database, int $count): void
    {
        for ($puzzle = 0; $puzzle < $count; $puzzle++) {
            $id = Uuid::uuid7()->toString();
            $database->executeStatement(
                "INSERT INTO puzzle SELECT (json_populate_record(p, json_build_object('id', CAST(:id AS TEXT), 'ean', null, 'identification_number', null))).* FROM puzzle p WHERE p.id = :source",
                ['id' => $id, 'source' => PuzzleFixture::PUZZLE_500_01],
            );
            $database->executeStatement("INSERT INTO puzzle_difficulty (puzzle_id, difficulty_score, difficulty_tier, confidence, sample_size, computed_at) VALUES (:id, 1.0, 4, 'high', 60, " . TestClock::SQL_NOW . ')', ['id' => $id]);

            for ($solver = 0; $solver < PlayerSkillCalculator::MIN_SOLVERS_PER_PUZZLE; $solver++) {
                $database->executeStatement(
                    'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type)'
                    . " VALUES (:id, :player, :puzzle, :seconds, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ", true, true, false, false, 1, 'solo')",
                    ['id' => Uuid::uuid7()->toString(), 'player' => $solver === 0 ? self::PLAYER : null, 'puzzle' => $id, 'seconds' => 3600 + $solver],
                );
            }
        }
    }
}
