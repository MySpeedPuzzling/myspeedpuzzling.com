<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\PruneSearchQueryLog;
use SpeedPuzzling\Web\Repository\SearchQueryLogRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes one batch of logged searches past the retention window (docs/features/search-query-log.md, 90 days). Returns
 * how many rows went; the command repeats until a batch comes back short.
 */
#[AsMessageHandler]
readonly final class PruneSearchQueryLogHandler
{
    public function __construct(
        private SearchQueryLogRepository $searchQueryLogRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PruneSearchQueryLog $message): int
    {
        $before = $this->clock->now()->modify("-{$message->retentionDays} days");

        return $this->searchQueryLogRepository->deleteOlderThan($before, $message->batchSize);
    }
}
