<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChooseStopwatchKind;
use SpeedPuzzling\Web\Message\PrepareStopwatch;
use SpeedPuzzling\Web\Message\ShowStopwatchJoinCode;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Value\StopwatchKind;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A stopwatch with one clock for each: no page makes one yet
 */
trait StopwatchesToJoin
{
    /**
     * @param list<string> $people as in the window: "#CODE" or a name
     * @return array{string, string} its id and its code
     */
    private function stopwatchToJoin(string $ownerId, array $people = [], null|string $puzzleId = null): array
    {
        $database = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $owner = $database->fetchOne('SELECT user_id FROM player WHERE id = ?', [$ownerId]);
        self::assertIsString($owner);
        $id = Uuid::uuid7();

        $bus->dispatch(new PrepareStopwatch($id, $owner, $puzzleId, $people));
        $bus->dispatch(new ChooseStopwatchKind($id, $owner, StopwatchKind::Each));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $bus->dispatch(new ShowStopwatchJoinCode($id, $owner));

        return [$id->toString(), $this->joinCodeOf($id->toString())];
    }

    private function joinCodeOf(string $stopwatchId): string
    {
        $nonce = self::getContainer()->get(Connection::class)->fetchOne('SELECT join_nonce FROM stopwatch WHERE id = ?', [$stopwatchId]);
        self::assertIsString($nonce);

        return self::getContainer()->get(StopwatchJoinCode::class)->fromNonce($nonce);
    }
}
