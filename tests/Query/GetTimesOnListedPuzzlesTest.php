<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetFeedViewerSets;
use SpeedPuzzling\Web\Query\GetPlayerBestSoloTimes;
use SpeedPuzzling\Web\Query\GetTimesOnListedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\TimesOnListedPuzzle;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\PuzzleCardLines;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetTimesOnListedPuzzlesTest extends KernelTestCase
{
    /**
     * One statement for two questions, so it has to answer both like the two that are asked elsewhere, and a list that asks in
     * its own statement (PuzzleCardLines::sqlListed()) gets the same, and so does Home (GetFeedViewerSets) - also about a time that
     * waits for verification, an unboxed one, a picture still secret and a puzzle without a brand
     */
    public function testItAnswersAsTheOtherTwoDo(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        /** @var list<string> $puzzleIds */
        $puzzleIds = $connection->fetchFirstColumn('SELECT id FROM puzzle');
        /** @var list<string> $playerIds */
        $playerIds = $connection->fetchFirstColumn('SELECT id FROM player');
        [$waiting, $unboxed, $withoutBrand] = $connection->fetchFirstColumn(
            "SELECT DISTINCT puzzle_id FROM puzzle_solving_time WHERE player_id = :player AND puzzling_type = 'solo' AND seconds_to_solve IS NOT NULL ORDER BY puzzle_id LIMIT 3",
            ['player' => PlayerFixture::PLAYER_REGULAR],
        );
        self::assertIsString($withoutBrand);
        $connection->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE puzzle_id = :id', ['id' => $waiting]);
        $connection->executeStatement('UPDATE puzzle_solving_time SET unboxed = true WHERE puzzle_id = :id', ['id' => $unboxed]);
        $connection->executeStatement("UPDATE puzzle SET hide_image_until = '2099-01-01' WHERE id = :id", ['id' => $unboxed]);
        $connection->executeStatement('UPDATE puzzle SET manufacturer_id = NULL WHERE id = :id', ['id' => $withoutBrand]);
        $seen = [];

        foreach ($playerIds as $playerId) {
            $times = self::getContainer()->get(GetTimesOnListedPuzzles::class)->ofPlayer($playerId, $puzzleIds);
            $best = array_filter(array_map(static fn (TimesOnListedPuzzle $time): null|int => $time->bestSolo, $times), is_int(...));
            $lines = array_map(static fn (TimesOnListedPuzzle $time): PuzzleCardLines => $time->cardLines, $times);
            $expectedBest = self::getContainer()->get(GetPlayerBestSoloTimes::class)->forPuzzles($playerId, $puzzleIds);
            $expectedLines = self::getContainer()->get(GetUserPuzzleStatuses::class)->byPlayerId($playerId)->puzzleCardLines;
            ksort($best);
            ksort($lines);
            ksort($expectedBest);
            ksort($expectedLines);
            /** @var array<string, null|string> $listed */
            $listed = $connection->fetchAllKeyValue('SELECT id, ' . PuzzleCardLines::sqlListed('puzzle.id') . ' FROM puzzle ORDER BY id', ['playerId' => $playerId, 'now' => TestClock::FROZEN_NOW]);
            $linesInAList = array_filter(array_map(PuzzleCardLines::ofListed(...), $listed));
            ksort($linesInAList);

            self::assertSame($expectedBest, $best);
            self::assertSame($expectedLines, $lines);
            self::assertSame($expectedLines, $linesInAList);

            // Home asks for all of them at once; a puzzle without a brand has a best time there
            $sets = self::getContainer()->get(GetFeedViewerSets::class)->forViewer($playerId);
            $feedBest = $sets->bestSeconds;
            $feedLines = $sets->cardLines;
            unset($feedBest[$withoutBrand]);
            ksort($feedBest);
            ksort($feedLines);
            self::assertSame($expectedBest, $feedBest);
            self::assertSame($expectedLines, $feedLines);

            foreach ($lines as $line) {
                $seen[$line->name] = true;
            }
        }

        self::assertArrayHasKey('One', $seen);
        self::assertArrayHasKey('TwoWithPredictions', $seen);
        self::assertSame([], self::getContainer()->get(GetTimesOnListedPuzzles::class)->ofPlayer(PlayerFixture::PLAYER_REGULAR, []));
    }
}
