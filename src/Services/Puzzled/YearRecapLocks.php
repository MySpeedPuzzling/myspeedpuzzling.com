<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use Doctrine\DBAL\Connection;

/**
 * Serialises the computes of "Puzzled" recaps (docs/features/puzzled-2026.md): two requests opening the same story at
 * once must neither compute it twice nor collide on the unique (player, year) key. Transaction-scoped Postgres
 * advisory locks like IdLock / ImportWriteLock - released by the commit or rollback of the transaction the
 * `doctrine_transaction` middleware opened around the handler, never session-level (FrankenPHP workers keep their
 * connections).
 *
 * Not final: a test replaces it to play "another request holds the lock" - within one connection (DAMA) an advisory
 * lock is re-entrant, so that branch can not happen there for real.
 */
class YearRecapLocks
{
    public function __construct(
        readonly private Connection $connection,
    ) {
    }

    public function lockPlayerRecap(string $playerId, int $year): void
    {
        $this->connection->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
            ['key' => self::playerKey($playerId, $year)],
        );
    }

    /**
     * False at once when another transaction holds it.
     */
    public function tryLockCommunity(int $year): bool
    {
        return $this->connection->executeQuery(
            'SELECT pg_try_advisory_xact_lock(hashtextextended(:key, 0))',
            ['key' => self::communityKey($year)],
        )->fetchOne() === true;
    }

    public function lockCommunity(int $year): void
    {
        $this->connection->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
            ['key' => self::communityKey($year)],
        );
    }

    private static function playerKey(string $playerId, int $year): string
    {
        return 'puzzled-recap:' . strtolower($playerId) . ':' . $year;
    }

    private static function communityKey(int $year): string
    {
        return 'puzzled-community:' . $year;
    }
}
