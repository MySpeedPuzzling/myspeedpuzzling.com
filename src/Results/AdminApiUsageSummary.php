<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * The headline numbers of /admin/api-usage: today, and the chosen window of the last N UTC days.
 * The status counts are disjoint: requests = ok + clientErrors + rateLimited + serverErrors (+ 3xx).
 */
readonly final class AdminApiUsageSummary
{
    public function __construct(
        public int $requestsToday,
        public int $requestsYesterday,
        public int $requests,
        public int $clientErrors,
        public int $rateLimited,
        public int $serverErrors,
        public int $apps,
        public int $tokens,
        // Players who used the API through an app (OAuth2 sign-in), not the apps' own calls
        public int $playersThroughApps,
        public null|DateTimeImmutable $lastRequestAt,
    ) {
    }

    // 4xx + 5xx; 429 is not an error of the caller nor ours, it is counted apart
    public function errors(): int
    {
        return $this->clientErrors + $this->serverErrors;
    }

    public function errorPercent(): null|float
    {
        return $this->requests > 0 ? round($this->errors() / $this->requests * 100, 1) : null;
    }
}
