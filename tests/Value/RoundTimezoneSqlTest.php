<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * RoundTimezone::sqlResolve() reads a round's zone exactly as resolve() does
 */
final class RoundTimezoneSqlTest extends KernelTestCase
{
    public function testSqlAndPhpResolveTheSameZone(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $stored = [null, 'America/Chicago', 'America/Coyhaique', 'America/Ciudad_Juarez', 'Europe/Kiev', 'Not/AZone'];
        $sql = 'SELECT ' . RoundTimezone::sqlResolve('CAST(:zone AS TEXT)', 'CAST(:event AS TEXT)', 'CAST(:series AS TEXT)');

        foreach ($stored as $zone) {
            foreach ([[null, null], ['mx', null], [null, 'cl'], ['xx', 'us']] as [$event, $series]) {
                self::assertSame(
                    RoundTimezone::resolve($zone, $event, $series),
                    $database->fetchOne($sql, ['zone' => $zone, 'event' => $event, 'series' => $series]),
                    sprintf('%s, %s, %s', $zone ?? 'null', $event ?? 'null', $series ?? 'null'),
                );
            }
        }
    }
}
