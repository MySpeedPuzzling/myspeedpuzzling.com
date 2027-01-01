<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeZone;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;

/**
 * Where somebody else's page is counted: the clock of the player the page is about. The zone is private
 * (docs/features/player-timezone.md): count with it, never print it or hand it to a template.
 */
readonly final class GetPlayerTimezone
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Their time zone, else their country's main one. Null while neither is known: nobody can say which hour it was there
     */
    public function of(string $playerId): null|DateTimeZone
    {
        if (Uuid::isValid($playerId) === false) {
            return null;
        }

        /** @var false|array{timezone: null|string, country: null|string} $row */
        $row = $this->database
            ->executeQuery('SELECT timezone, country FROM player WHERE id = :playerId', ['playerId' => $playerId])
            ->fetchAssociative();

        return $row === false ? null : TimezoneIdentifier::clockOf($row['timezone'], $row['country']);
    }
}
