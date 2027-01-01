<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/**
 * What the code of a stopwatch is made from (StopwatchJoinCode), for its owner alone
 */
readonly final class GetStopwatchJoinNonce
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function ofOwner(string $stopwatchId, string $playerId): null|string
    {
        if (Uuid::isValid($stopwatchId) === false) {
            return null;
        }

        /** @var false|null|string $nonce */
        $nonce = $this->database->fetchOne(
            'SELECT join_nonce FROM stopwatch WHERE id = :stopwatchId AND player_id = :playerId',
            ['stopwatchId' => $stopwatchId, 'playerId' => $playerId],
        );

        return $nonce === false ? null : $nonce;
    }
}
