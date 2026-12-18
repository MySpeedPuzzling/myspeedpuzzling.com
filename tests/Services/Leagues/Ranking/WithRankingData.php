<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\Ranking;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @phpstan-require-extends KernelTestCase
 */
trait WithRankingData
{
    private function rankingData(): RankingData
    {
        $container = self::getContainer();

        return new RankingData(
            $container->get(Connection::class),
            $container->get(MessageBusInterface::class),
            $container->get(LeagueRankingRepository::class),
            $container->get(EntityManagerInterface::class),
        );
    }
}
