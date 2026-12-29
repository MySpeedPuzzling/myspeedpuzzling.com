<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\DriverException;
use Psr\Log\LoggerInterface;

/**
 * Reads that are nice to have: an answer that takes longer than its limit is stopped by the database and is null, like
 * one that failed - the page goes on without it. For reads only: the transaction that carries the limit is always rolled
 * back, which also gives the connection its usual limit back.
 */
readonly final class TimeLimitedQueries
{
    private const string QUERY_CANCELED = '57014';

    public function __construct(
        private Connection $database,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @template T
     * @param Closure(): T $read
     * @param int<1, max> $milliseconds of each statement in $read
     * @return null|T
     */
    public function read(Closure $read, int $milliseconds): mixed
    {
        try {
            $this->database->beginTransaction();

            try {
                $this->database->executeStatement('SET LOCAL statement_timeout = ' . $milliseconds);

                return $read();
            } finally {
                $this->database->rollBack();
            }
        } catch (Exception $exception) {
            if ($exception instanceof DriverException && $exception->getSQLState() === self::QUERY_CANCELED) {
                $this->logger->info('A query was stopped at its time limit', ['exception' => $exception, 'milliseconds' => $milliseconds]);
            } else {
                $this->logger->warning('A query the page can go without failed', ['exception' => $exception]);
            }

            return null;
        }
    }
}
