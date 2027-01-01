<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeZone;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Where somebody else's page is counted: the clock of the player the page is about. The zone is private
 * (docs/features/player-timezone.md): count with it, never print it or hand it to a template.
 *
 * Remembered for the request: several parts of a page ask for the same player. A page that read the player already
 * (GetPlayerProfile::byId()) told it here, so it asks nothing.
 */
final class GetPlayerTimezone implements ResetInterface
{
    /** @var array<string, null|DateTimeZone> by player id, null = nobody knows */
    private array $known = [];

    public function __construct(
        private readonly Connection $database,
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

        if (array_key_exists(strtolower($playerId), $this->known) === false) {
            /** @var false|array{timezone: null|string, country: null|string} $row */
            $row = $this->database
                ->executeQuery('SELECT timezone, country FROM player WHERE id = :playerId', ['playerId' => $playerId])
                ->fetchAssociative();

            $this->remember($playerId, $row['timezone'] ?? null, $row['country'] ?? null);
        }

        return $this->known[strtolower($playerId)];
    }

    /**
     * What a statement that reads the player anyway found out
     */
    public function remember(string $playerId, null|string $timezone, null|string $country): void
    {
        $this->known[strtolower($playerId)] = TimezoneIdentifier::clockOf($timezone, $country);
    }

    public function reset(): void
    {
        $this->known = [];
    }
}
