<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Value\ClientDevice;

readonly final class ResultEntryRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The form sent again (a lost answer, the automatic retry) is the same result: the first device stays.
     */
    public function recordOnce(string $resultId, string $playerId, ClientDevice $device, DateTimeImmutable $now): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO result_entry (result_id, player_id, device, added_at)
             VALUES (:resultId, :playerId, :device, :addedAt)
             ON CONFLICT (result_id) DO NOTHING',
            [
                'resultId' => $resultId,
                'playerId' => $playerId,
                'device' => $device->value,
                'addedAt' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
            ],
        );
    }
}
