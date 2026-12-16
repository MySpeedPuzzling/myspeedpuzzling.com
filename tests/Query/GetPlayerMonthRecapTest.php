<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetPlayerMonthRecap;
use SpeedPuzzling\Web\Results\MonthRecapSolve;
use SpeedPuzzling\Web\Tests\ClonesSolvingTimes;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What a month recap counts and shows (docs/features/month-recap.md "What is counted")
 */
final class GetPlayerMonthRecapTest extends KernelTestCase
{
    use ClonesSolvingTimes;

    public function testTheMonthAsItsRecapShowsIt(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $query = self::getContainer()->get(GetPlayerMonthRecap::class);
        $month = new DateTimeImmutable('2021-03-01');

        self::assertFalse($query->hasSolve(PlayerFixture::PLAYER_REGULAR, $month));
        self::assertSame([], $query(PlayerFixture::PLAYER_REGULAR, $month)->solves);

        $add = fn (string $source, string $finishedAt, array $changes = []): string => $this->cloneSolvingTime($source, ['finished_at' => $finishedAt, 'tracked_at' => $finishedAt, 'suspicious' => false, ...$changes]);
        $solo = ['first_attempt' => false, 'puzzle_id' => PuzzleFixture::PUZZLE_500_01];
        $add(PuzzleSolvingTimeFixture::TIME_01, '2021-02-10 10:00:00', [...$solo, 'seconds_to_solve' => 3000]);

        // Marked, and known only to its year: not in the month
        $add(PuzzleSolvingTimeFixture::TIME_01, '2021-03-10 10:00:00', [...$solo, 'seconds_to_solve' => 900, 'suspicious' => true]);
        $add(PuzzleSolvingTimeFixture::TIME_01, '2021-03-01 00:00:00', [...$solo, 'seconds_to_solve' => 900, 'finished_at_precision' => 'year']);
        self::assertFalse($query->hasSolve(PlayerFixture::PLAYER_REGULAR, $month));

        $add(PuzzleSolvingTimeFixture::TIME_01, '2021-03-01 00:00:00', [...$solo, 'seconds_to_solve' => 2800, 'finished_puzzle_photo' => 'mine.jpg']);
        // Known to its month alone: a solve of the month, of no day
        $add(PuzzleSolvingTimeFixture::TIME_01, '2021-03-01 00:00:00', [...$solo, 'seconds_to_solve' => 2900, 'finished_at_precision' => 'month', 'tracked_at' => '2021-03-20 10:00:00']);
        $add(PuzzleSolvingTimeFixture::TIME_12, '2021-03-31 23:59:00', ['finished_puzzle_photo' => 'held-back-photo.jpg']);
        $add(PuzzleSolvingTimeFixture::TIME_01, '2021-04-01 00:00:00', $solo);

        $database->executeStatement("UPDATE puzzle SET image = 'made-up.jpg', image_ratio = 1.4, hide_image_until = NULL WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_01]);
        $database->executeStatement("UPDATE puzzle SET image = 'held-back.jpg', hide_image_until = '2999-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_1000_01]);

        self::assertTrue($query->hasSolve(PlayerFixture::PLAYER_REGULAR, $month));
        $recap = $query(PlayerFixture::PLAYER_REGULAR, $month);

        self::assertSame(2000, $recap->pieces);
        self::assertSame([1, null, 31], array_map(static fn (MonthRecapSolve $solve): null|int => $solve->day, $recap->solves));
        self::assertSame([true, false, false], array_map(static fn (MonthRecapSolve $solve): bool => $solve->personalBest, $recap->solves), 'faster than all before it');
        self::assertSame([true, true, false], array_map(static fn (MonthRecapSolve $solve): bool => $solve->solo, $recap->solves));
        self::assertSame(['made-up.jpg', 'made-up.jpg', null], array_map(static fn (MonthRecapSolve $solve): null|string => $solve->image, $recap->solves), 'a picture still held back is never shown');
        self::assertSame([['mine.jpg'], [], []], array_map(static fn (MonthRecapSolve $solve): array => $solve->photos, $recap->solves), 'nor a photo of it');

        // A puzzle still secret is not told by the month it was solved in
        $database->executeStatement("UPDATE puzzle SET hide_until = '2999-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_01]);
        self::assertCount(1, $query(PlayerFixture::PLAYER_REGULAR, clone $month)->solves);
    }
}
