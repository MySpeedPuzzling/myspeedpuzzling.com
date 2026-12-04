<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Value\League\LeagueWeeksVersion;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

abstract class LeagueHandlerTestCase extends KernelTestCase
{
    protected MessageBusInterface $messageBus;
    protected Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function count(string $sql, array $params = []): int
    {
        $value = $this->connection->fetchOne($sql, $params);

        return is_numeric($value) ? (int) $value : 0;
    }

    protected function weeksVersion(string $leagueId): string
    {
        $league = self::getContainer()->get(LeagueRepository::class)->get($leagueId);

        return LeagueWeeksVersion::of(LeagueWeeksVersion::settingsOf(
            self::getContainer()->get(LeagueWeekRepository::class)->ofLeague($league),
            self::getContainer()->get(LeagueWeekRoundRepository::class)->ofLeague($league),
        ));
    }

    /**
     * A fresh unit of work - the next read sees what the handler wrote, not the cached entities.
     */
    protected function clear(): void
    {
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
    }
}
