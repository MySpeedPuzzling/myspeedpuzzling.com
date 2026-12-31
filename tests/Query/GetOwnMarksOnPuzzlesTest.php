<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetOwnMarksOnPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The narrow read of the site search must never say something else than the one every other list uses
 */
final class GetOwnMarksOnPuzzlesTest extends KernelTestCase
{
    public function testEveryPlayerHasTheSameTicksAndHeartsAsInEveryOtherList(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $marks = self::getContainer()->get(GetOwnMarksOnPuzzles::class);
        $statuses = self::getContainer()->get(GetUserPuzzleStatuses::class);

        /** @var list<string> $puzzles */
        $puzzles = $database->executeQuery('SELECT id FROM puzzle ORDER BY id')->fetchFirstColumn();
        /** @var list<string> $players */
        $players = $database->executeQuery('SELECT id FROM player ORDER BY id')->fetchFirstColumn();
        $solved = $wished = 0;
        $different = [];

        foreach ($players as $player) {
            $narrow = $marks->ofPlayer($player, $puzzles);
            $whole = $statuses->byPlayerId($player);

            foreach ($puzzles as $puzzle) {
                $solved += (int) $whole->isSolved($puzzle);
                $wished += (int) $whole->isWished($puzzle);

                if ($narrow->isSolved($puzzle) !== $whole->isSolved($puzzle) || $narrow->isWished($puzzle) !== $whole->isWished($puzzle)) {
                    $different[] = "{$player} {$puzzle}";
                }
            }
        }

        self::assertSame([], $different);
        self::assertGreaterThan(0, $solved, 'Premise: the fixtures hold solved puzzles');
        self::assertGreaterThan(0, $wished, 'Premise: the fixtures hold wishes');
    }

    public function testNothingAskedOrNobodyAskingIsNoMark(): void
    {
        self::bootKernel();
        $marks = self::getContainer()->get(GetOwnMarksOnPuzzles::class);

        self::assertFalse($marks->ofPlayer('018d0000-0000-0000-0000-000000000001', [])->isSolved('018d0002-0000-0000-0000-000000000001'));
        self::assertFalse($marks->ofPlayer('nobody', ['018d0002-0000-0000-0000-000000000001'])->isSolved('018d0002-0000-0000-0000-000000000001'));
    }
}
