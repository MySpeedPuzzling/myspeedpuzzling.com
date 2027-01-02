<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetPuzzlingTeamDetail;
use SpeedPuzzling\Web\Results\PuzzlingTeamTime;
use SpeedPuzzling\Web\Tests\DataFixtures\DuplicateResultsFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetPuzzlingTeamDetailTest extends KernelTestCase
{
    /**
     * Both results are of one day, a day without an hour: the one logged later is the newer one
     */
    public function testTheResultLoggedLastLeadsItsDay(): void
    {
        $teamId = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT puzzling_team_id FROM puzzle_solving_time WHERE id = :timeId',
            ['timeId' => DuplicateResultsFixture::TIME_TEAMMATE_A],
        );
        self::assertIsString($teamId);

        self::assertSame(
            [DuplicateResultsFixture::TIME_TEAMMATE_B, DuplicateResultsFixture::TIME_TEAMMATE_A],
            array_map(
                static fn (PuzzlingTeamTime $time): string => $time->timeId,
                self::getContainer()->get(GetPuzzlingTeamDetail::class)->times($teamId, viewerPlayerId: null),
            ),
        );
    }
}
