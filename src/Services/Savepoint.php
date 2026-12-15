<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Closure;
use Doctrine\DBAL\Connection;
use Throwable;

/**
 * Runs something that may fail inside the caller's transaction without poisoning it. A named savepoint, not a nested
 * beginTransaction(): DBAL's commit() lowers the nesting level even when releasing the savepoint fails (an aborted
 * transaction), so the rollBack() after it would roll back the caller's own level. Outside a transaction a failed
 * statement poisons nothing - no savepoint needed.
 */
final class Savepoint
{
    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function run(Connection $connection, string $name, Closure $work): mixed
    {
        if ($connection->isTransactionActive() === false) {
            return $work();
        }

        $connection->createSavepoint($name);

        try {
            $result = $work();
            // Fails when a statement failed inside, also one the work swallowed
            $connection->releaseSavepoint($name);

            return $result;
        } catch (Throwable $e) {
            $connection->rollbackSavepoint($name);

            throw $e;
        }
    }
}
