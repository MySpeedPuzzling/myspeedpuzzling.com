<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

trait BuildsAdvanceRunScene
{
    private function scene(): AdvanceRunScene
    {
        $container = self::getContainer();

        return new AdvanceRunScene(
            $container->get(MessageBusInterface::class),
            $container->get(ClockInterface::class),
            $container->get(Connection::class),
            $container->get(EntityManagerInterface::class),
            $container->get(FakeOnlineMediaStorage::class),
        );
    }
}
