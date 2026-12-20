<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\Puzzled\RecapState;

/**
 * The version and moment of a stored "Puzzled" recap / community snapshot (RecapFreshness) - straight from the
 * database, so a handler that waited for the lock sees what the request before it committed.
 */
readonly final class GetYearRecapState
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function ofPlayer(string $playerId, int $year): null|RecapState
    {
        if (Uuid::isValid($playerId) === false) {
            return null;
        }

        /** @var false|array{facts_version: int, computed_at: string} $row */
        $row = $this->database->executeQuery(
            'SELECT facts_version, computed_at FROM player_year_recap WHERE player_id = :playerId AND year = :year',
            ['playerId' => $playerId, 'year' => $year],
        )->fetchAssociative();

        return $row === false ? null : self::state($row);
    }

    /**
     * Whether the player added a result of their own after this moment (RecapFreshness: a story opened after a new
     * result tells it, instead of waiting for the day to pass). Only the player's own rows - a result a team mate
     * tracked follows the 24 hours.
     */
    public function hasResultTrackedAfter(string $playerId, DateTimeImmutable $moment): bool
    {
        if (Uuid::isValid($playerId) === false) {
            return false;
        }

        return $this->database->executeQuery(
            'SELECT EXISTS (SELECT 1 FROM puzzle_solving_time WHERE player_id = :playerId AND tracked_at > :moment)',
            ['playerId' => $playerId, 'moment' => $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')],
        )->fetchOne() === true;
    }

    public function ofCommunity(int $year): null|RecapState
    {
        /** @var false|array{facts_version: int, computed_at: string} $row */
        $row = $this->database->executeQuery(
            'SELECT facts_version, computed_at FROM year_recap_community WHERE year = :year',
            ['year' => $year],
        )->fetchAssociative();

        return $row === false ? null : self::state($row);
    }

    /**
     * @param array{facts_version: int, computed_at: string} $row
     */
    private static function state(array $row): RecapState
    {
        return new RecapState(
            factsVersion: $row['facts_version'],
            computedAt: new DateTimeImmutable($row['computed_at'], new DateTimeZone('UTC')),
        );
    }
}
