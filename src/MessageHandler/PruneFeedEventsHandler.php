<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\PruneFeedEvents;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes every feed row older than 90 days, of every kind (D5). A genuine bulk operation over rows nobody needs one by
 * one, so it is SQL in batches of 10k (the CLAUDE.md exception, like the notifications prune) - nothing else refers to
 * a feed row.
 */
#[AsMessageHandler]
readonly final class PruneFeedEventsHandler
{
    public const int KEEP_DAYS = 90;
    private const int BATCH = 10_000;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PruneFeedEvents $message): int
    {
        $before = $this->clock->now()->modify('-' . self::KEEP_DAYS . ' days')->format('Y-m-d H:i:s');
        $deleted = 0;

        do {
            $batch = (int) $this->database->executeStatement(
                'DELETE FROM feed_event WHERE id IN (SELECT id FROM feed_event WHERE occurred_at < :before LIMIT ' . self::BATCH . ')',
                ['before' => $before],
            );
            $deleted += $batch;
        } while ($batch === self::BATCH);

        return $deleted;
    }
}
