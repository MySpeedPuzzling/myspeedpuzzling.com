<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Assert;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The first screen's community showcase (CommunityShowcase) - the web homepage and the apps' guest Home - in the state
 * its tests need, written straight into the test's rolled-back transaction.
 */
final class CommunityShowcaseScenario
{
    public const string PLACEHOLDER_IMAGE = '/img/placeholder-puzzle.jpg';

    // "Today in the community": four solves of PLAYER_REGULAR, the newest first, all within the last 24 hours
    public const string TODAY_SECRET_PUZZLE = PuzzleFixture::PUZZLE_1000_05;
    public const string TODAY_SECRET_NAME = 'Secret Reveal Showcase Puzzle';
    public const string TODAY_SECRET_IMAGE = 'puzzles/today-secret.jpg';
    public const string TODAY_UNAPPROVED_PUZZLE = PuzzleFixture::PUZZLE_UNAPPROVED;
    public const string TODAY_UNAPPROVED_IMAGE = 'puzzles/today-unapproved.jpg';
    public const string TODAY_HELD_BACK_PUZZLE = PuzzleFixture::PUZZLE_500_01;
    public const string TODAY_HELD_BACK_IMAGE = 'puzzles/today-held-back.jpg';
    public const string TODAY_SHOWN_PUZZLE = PuzzleFixture::PUZZLE_500_02;
    public const string TODAY_SHOWN_IMAGE = 'puzzles/today-shown.jpg';

    /**
     * Every solved puzzle gets a landscape cover of its own: `puzzles/cover-<id>.jpg`
     */
    public static function coversOnSolvedPuzzles(Connection $connection): void
    {
        $connection->executeStatement(
            "UPDATE puzzle SET image = 'puzzles/cover-' || puzzle.id || '.jpg', image_ratio = 1.36
             WHERE puzzle.id IN (SELECT puzzle_id FROM puzzle_statistics WHERE solved_times_count > 0)",
        );
    }

    /**
     * Four solves within the last 24 hours, newer than every fixture's: a secret puzzle (the newest - shown, it would
     * push the oldest of the three latest off the card), an unapproved puzzle whose cover shows, a puzzle whose image
     * is held back, and an ordinary one whose cover shows.
     */
    public static function todaysSolves(Connection $connection): void
    {
        $puzzles = [
            [self::TODAY_SECRET_PUZZLE, self::TODAY_SECRET_IMAGE, '1 minute'],
            [self::TODAY_UNAPPROVED_PUZZLE, self::TODAY_UNAPPROVED_IMAGE, '2 minutes'],
            [self::TODAY_HELD_BACK_PUZZLE, self::TODAY_HELD_BACK_IMAGE, '3 minutes'],
            [self::TODAY_SHOWN_PUZZLE, self::TODAY_SHOWN_IMAGE, '4 minutes'],
        ];

        foreach ($puzzles as [$puzzleId, $image, $ago]) {
            $connection->executeStatement(
                'UPDATE puzzle SET image = :image, image_ratio = 1.36 WHERE id = :id',
                ['image' => $image, 'id' => $puzzleId],
            );
            $connection->executeStatement(
                "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count)
                 VALUES (:id, :player, :puzzle, 2400, " . TestClock::SQL_NOW . " - INTERVAL '{$ago}', " . TestClock::SQL_NOW . " - INTERVAL '{$ago}', true, false, 'solo', 1)",
                ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => $puzzleId],
            );
        }

        $connection->executeStatement(
            'UPDATE puzzle SET name = :name, hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = :id",
            ['name' => self::TODAY_SECRET_NAME, 'id' => self::TODAY_SECRET_PUZZLE],
        );
        $connection->executeStatement(
            'UPDATE puzzle SET hide_image_until = ' . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = :id",
            ['id' => self::TODAY_HELD_BACK_PUZZLE],
        );
    }

    /**
     * The card of todaysSolves(): the secret puzzle is not named, the held-back puzzle is listed with the placeholder
     * cover (its solve stays), the unapproved and the ordinary one with their covers
     */
    public static function assertTodayShowsOnlyPublicCovers(Crawler $today): void
    {
        $solves = $today->filter('a.community-today-solve');
        Assert::assertCount(3, $solves, 'The secret puzzle\'s solve pushed one off the card, or a solve is missing.');
        Assert::assertStringNotContainsString(self::TODAY_SECRET_NAME, $today->text(), 'A secret puzzle is named before its reveal.');

        $expected = [
            [self::TODAY_UNAPPROVED_PUZZLE, self::TODAY_UNAPPROVED_IMAGE],
            [self::TODAY_HELD_BACK_PUZZLE, null],
            [self::TODAY_SHOWN_PUZZLE, self::TODAY_SHOWN_IMAGE],
        ];

        foreach ($expected as $index => [$puzzleId, $image]) {
            $solve = $solves->eq($index);
            Assert::assertStringEndsWith('/puzzle/' . $puzzleId, (string) $solve->attr('href'));
            Assert::assertStringEndsWith('/puzzle-card/' . $puzzleId, (string) $solve->attr('data-opens-puzzle-card'), 'The row does not open the puzzle\'s card.');
            $src = (string) $solve->filter('img')->attr('src');

            if ($image === null) {
                Assert::assertSame(self::PLACEHOLDER_IMAGE, $src, 'An image that must not show yet is on the card.');
            } else {
                Assert::assertStringContainsString($image, $src);
            }
        }

        $html = $today->html();
        Assert::assertStringNotContainsString(self::TODAY_HELD_BACK_IMAGE, $html, 'A held-back image is on the card.');
        Assert::assertStringNotContainsString(self::TODAY_SECRET_IMAGE, $html, 'A secret puzzle\'s image is on the card.');
    }
}
