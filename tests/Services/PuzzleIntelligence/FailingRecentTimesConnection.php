<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;

/**
 * GetCandidatePrediction's connection with v11's statement (the only list it reads) failing in the database itself, so the
 * open transaction is really aborted; everything else goes to the real connection.
 */
final class FailingRecentTimesConnection extends Connection
{
    public function __construct(private readonly Connection $real)
    {
    }

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        return $this->real->fetchAllAssociative('SELECT * FROM a_table_that_does_not_exist');
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        return $this->real->fetchAssociative($query, $params, $types);
    }

    public function executeQuery(string $sql, array $params = [], array $types = [], null|QueryCacheProfile $qcp = null): Result
    {
        return $this->real->executeQuery($sql, $params, $types, $qcp);
    }
}
