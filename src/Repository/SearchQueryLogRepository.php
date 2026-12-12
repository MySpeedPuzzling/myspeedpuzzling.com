<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\SearchQueryLog;

readonly final class SearchQueryLogRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(SearchQueryLog $log): void
    {
        $this->entityManager->persist($log);
    }

    /**
     * A genuine bulk delete (the retention prune, thousands of rows a day that are never loaded): native SQL in batches,
     * each in its own transaction - returns how many rows went.
     */
    public function deleteOlderThan(DateTimeImmutable $before, int $batchSize): int
    {
        return (int) $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM search_query_log WHERE id IN (
                SELECT id FROM search_query_log
                WHERE searched_at < :before
                LIMIT :batchSize
            )',
            [
                'before' => $before->format('Y-m-d H:i:s'),
                'batchSize' => $batchSize,
            ],
        );
    }
}
