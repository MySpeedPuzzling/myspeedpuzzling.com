<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\HintType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The own profile has one notice at a time (OneNoticeOnOwnProfileTest): takes away what goes before the one a test is about
 */
trait NothingElseOnOwnProfile
{
    /**
     * The fixtures' players have two first tries of one puzzle, some a result twice or a copy we removed
     */
    private function nothingToCheck(KernelBrowser $browser): void
    {
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE puzzle_solving_time SET first_attempt = false');
        $connection->executeStatement("UPDATE result_duplicate_case SET status = 'both_real' WHERE status = 'open'");
        $connection->executeStatement('DELETE FROM result_auto_removal');
    }

    private function puzzledClosed(KernelBrowser $browser, string $playerId): void
    {
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO dismissed_hint (id, player_id, type, dismissed_at) VALUES (:id, :player, :type, :now)',
            ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'type' => HintType::Puzzled2026Entry->value, 'now' => TestClock::sqlParameter()],
        );
    }
}
