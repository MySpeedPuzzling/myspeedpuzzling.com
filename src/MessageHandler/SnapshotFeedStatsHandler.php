<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\SnapshotFeedStats;
use SpeedPuzzling\Web\Repository\FeedDailyStatRepository;
use SpeedPuzzling\Web\Services\HomeFeed\FeedStatsCounter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Copies the feed counters' daily totals into feed_daily_stats. Idempotent: the counters hold totals and the table keeps
 * the greater number - running it twice, or for a day still counting, changes nothing wrongly.
 */
#[AsMessageHandler]
readonly final class SnapshotFeedStatsHandler
{
    public function __construct(
        private FeedStatsCounter $counter,
        private FeedDailyStatRepository $repository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int rows stored
     */
    public function __invoke(SnapshotFeedStats $message): int
    {
        $today = $this->clock->now();
        $stored = 0;

        for ($daysAgo = max(1, $message->days) - 1; $daysAgo >= 0; $daysAgo--) {
            $day = $today->modify("-{$daysAgo} days");
            $stored += $this->repository->storeTotals($day, $this->counter->totals($day));
        }

        return $stored;
    }
}
