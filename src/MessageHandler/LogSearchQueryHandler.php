<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\SearchQueryLog;
use SpeedPuzzling\Web\Message\LogSearchQuery;
use SpeedPuzzling\Web\Repository\SearchQueryLogRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stores a searched text (docs/features/search-query-log.md): trimmed and cut to SearchQueryLog::MAX_QUERY_LENGTH
 * characters; a text that is empty after trimming is no search and writes nothing.
 */
#[AsMessageHandler]
readonly final class LogSearchQueryHandler
{
    public function __construct(
        private SearchQueryLogRepository $searchQueryLogRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(LogSearchQuery $message): void
    {
        $query = trim(mb_substr(trim($message->query), 0, SearchQueryLog::MAX_QUERY_LENGTH));

        if ($query === '') {
            return;
        }

        $this->searchQueryLogRepository->save(new SearchQueryLog(
            id: Uuid::uuid7(),
            searchedAt: $this->clock->now(),
            query: $query,
            locale: mb_substr($message->locale, 0, 8),
            surface: $message->surface,
            resultCount: $message->resultCount === null ? null : max(0, $message->resultCount),
            signedIn: $message->signedIn,
            platform: $message->platform,
        ));
    }
}
