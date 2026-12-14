<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AppAnalytics;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/**
 * APPS_PUBLIC_SINCE (docs/features/feature_flags.md): the UTC day both apps became public in the stores, empty = not
 * yet. Until that day /get-app never leads to a store, and the app statistics leave out everybody who came before it -
 * the testers.
 */
readonly class AppLaunch
{
    public function __construct(
        private ClockInterface $clock,
        private string $appsPublicSince,
    ) {
    }

    public function day(): null|DateTimeImmutable
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $this->appsPublicSince, new DateTimeZone('UTC'));

        // Anything that is not a whole valid date (2027-02-31 rolls over) = not public
        return $day !== false && $day->format('Y-m-d') === $this->appsPublicSince ? $day : null;
    }

    public function isPublic(): bool
    {
        $day = $this->day();

        return $day !== null && $day <= $this->clock->now();
    }
}
