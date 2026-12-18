<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * One user of the API in the window: an OAuth2 app (its own client_credentials calls and every
 * player signed in through it, summed) or one personal access token.
 */
readonly final class AdminApiUsageUserRow
{
    public function __construct(
        // "app:{clientId}" or "pat:{tokenId}" - the chart's group key
        public string $key,
        public bool $isApp,
        // App name or token name; null when the app or token no longer exists
        public null|string $name,
        public null|string $clientIdentifier,
        // The app's registration request (admin detail page)
        public null|string $clientRequestId,
        public bool $tokenRevoked,
        public null|string $ownerId,
        public null|string $ownerName,
        public null|string $ownerCode,
        // Players who used the app through an OAuth2 sign-in in the window
        public int $players,
        public int $requests,
        public int $clientErrors,
        public int $rateLimited,
        public int $serverErrors,
        public int $durationMsTotal,
        // Busiest minute of one caller of this row (one token, one player of the app or the app itself)
        public null|int $peakRequestsPerMinute,
        public null|DateTimeImmutable $lastRequestAt,
    ) {
    }

    public function errors(): int
    {
        return $this->clientErrors + $this->serverErrors;
    }

    public function averageMs(): null|int
    {
        return $this->requests > 0 ? intdiv($this->durationMsTotal, $this->requests) : null;
    }
}
