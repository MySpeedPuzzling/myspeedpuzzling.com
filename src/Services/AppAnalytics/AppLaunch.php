<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AppAnalytics;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\Platform;

/**
 * APP_PUBLIC_SINCE_IOS / _ANDROID (docs/features/feature_flags.md): the UTC day each app became public in its store,
 * empty = not yet. Until that day nothing leads to that store, and until the first of the two days the app statistics
 * show the testers.
 */
readonly class AppLaunch
{
    public function __construct(
        private ClockInterface $clock,
        private string $iosPublicSince,
        private string $androidPublicSince,
    ) {
    }

    /**
     * The day the first app became public, null while none is.
     */
    public function firstDay(): null|DateTimeImmutable
    {
        $days = array_filter([$this->publicSince(Platform::Ios), $this->publicSince(Platform::Android)]);

        return $days === [] ? null : min($days);
    }

    public function isPublic(Platform $app): bool
    {
        return $this->publicSince($app) !== null;
    }

    /**
     * The UTC day the app became public in its store, null while it is not.
     */
    public function publicSince(Platform $app): null|DateTimeImmutable
    {
        $value = match ($app) {
            Platform::Ios => $this->iosPublicSince,
            Platform::Android => $this->androidPublicSince,
            Platform::Web => '',
        };

        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        // Anything that is not a whole valid date (2027-02-31 rolls over) = not public
        return $day !== false && $day->format('Y-m-d') === $value && $day <= $this->clock->now() ? $day : null;
    }
}
