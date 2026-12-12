<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\SearchSurface;

/**
 * A text somebody searched for (docs/features/search-query-log.md) - nothing that identifies them: no player, session,
 * IP or user agent, only whether they were signed in. SearchQueryLogTest pins this property list.
 */
readonly final class LogSearchQuery
{
    public function __construct(
        public string $query,
        public SearchSurface $surface,
        public string $locale,
        public null|int $resultCount,
        public bool $signedIn,
        public Platform $platform,
    ) {
    }
}
