<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetSeriesEditionIds;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetSeriesEditionIdsTest extends KernelTestCase
{
    public function testTheEditionsOfASeriesInPersonAndNoneOfAnOnlineOne(): void
    {
        $query = self::getContainer()->get(GetSeriesEditionIds::class);
        $database = self::getContainer()->get(Connection::class);
        $editions = $database->fetchFirstColumn('SELECT id FROM competition WHERE series_id = ? ORDER BY id', [CompetitionSeriesFixture::SERIES_EJJ]);
        self::assertNotSame([], $editions);

        $database->executeStatement('UPDATE competition_series SET is_online = false WHERE id = ?', [CompetitionSeriesFixture::SERIES_EJJ]);
        self::assertSame($editions, $query->ofInPerson(CompetitionSeriesFixture::SERIES_EJJ));

        $database->executeStatement('UPDATE competition_series SET is_online = true WHERE id = ?', [CompetitionSeriesFixture::SERIES_EJJ]);
        self::assertSame([], $query->ofInPerson(CompetitionSeriesFixture::SERIES_EJJ));
    }
}
