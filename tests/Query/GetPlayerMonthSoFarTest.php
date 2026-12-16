<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetPlayerMonthSoFar;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetPlayerMonthSoFarTest extends KernelTestCase
{
    public function testTheMonthCountsSoloAndPairResultsOfThatMonthOnly(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $query = self::getContainer()->get(GetPlayerMonthSoFar::class);
        $month = new DateTimeImmutable('2021-03-17 15:00:00');

        self::assertSame(0, $query(PlayerFixture::PLAYER_REGULAR, $month)->solves);

        foreach (
            [
                PuzzleSolvingTimeFixture::TIME_01 => '2021-03-01 00:00:00',
                // A pair result (1000 pieces)
                PuzzleSolvingTimeFixture::TIME_12 => '2021-03-31 23:59:00',
                // Outside: the neighbouring months
                PuzzleSolvingTimeFixture::TIME_06 => '2021-02-28 23:59:00',
                PuzzleSolvingTimeFixture::TIME_07 => '2021-04-01 00:00:00',
                // Still to be checked: never counted
                PuzzleSolvingTimeFixture::TIME_08 => '2021-03-10 10:00:00',
            ] as $timeId => $finishedAt
        ) {
            $database->executeStatement(
                'UPDATE puzzle_solving_time SET finished_at = :finishedAt, suspicious = :suspicious WHERE id = :id',
                ['finishedAt' => $finishedAt, 'suspicious' => $timeId === PuzzleSolvingTimeFixture::TIME_08 ? 'true' : 'false', 'id' => $timeId],
            );
        }

        $database->executeStatement("UPDATE puzzle SET image = 'made-up.jpg', hide_image_until = NULL WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_01]);
        $database->executeStatement("UPDATE puzzle SET image = 'held-back.jpg', hide_image_until = '2999-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_1000_01]);

        $result = $query(PlayerFixture::PLAYER_REGULAR, $month);

        self::assertSame(2, $result->solves);
        self::assertSame(1500, $result->pieces);
        self::assertSame(['made-up.jpg'], $result->pictures, 'a picture still held back is never shown');
        self::assertSame(PuzzleSolvingTimeFixture::TIME_12, $result->newestTimeId, 'the newest counts with a held back picture too');
        self::assertSame('2021-03', $result->month->format('Y-m'));
    }
}
