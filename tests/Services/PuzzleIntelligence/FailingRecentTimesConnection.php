<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;

/**
 * A reader's connection whose lists (GetCandidatePrediction: v11's statement) or single rows (GetPlayerOwnRecord: v12's) fail
 * in the database itself, so the open transaction is really aborted; everything else goes to the real connection.
 */
final class FailingRecentTimesConnection extends Connection
{
    public function __construct(private readonly Connection $real, private readonly string $failOn = 'fetchAllAssociative')
    {
    }

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        return $this->real->fetchAllAssociative(...$this->failOn === __FUNCTION__ ? ['SELECT * FROM a_table_that_does_not_exist'] : [$query, $params, $types]);
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        return $this->real->fetchAssociative(...$this->failOn === __FUNCTION__ ? ['SELECT * FROM a_table_that_does_not_exist'] : [$query, $params, $types]);
    }

    public function executeQuery(string $sql, array $params = [], array $types = [], null|QueryCacheProfile $qcp = null): Result
    {
        return $this->real->executeQuery($sql, $params, $types, $qcp);
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        return $this->real->executeStatement($sql, $params, $types);
    }

    public function isTransactionActive(): bool
    {
        return $this->real->isTransactionActive();
    }
}
