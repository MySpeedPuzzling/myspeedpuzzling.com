<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * The moment an organiser pressed a start button, as the page measured it on its synced server clock (`clicked_at`, epoch
 * milliseconds) - so a slow request does not make the start late. Believed only within a strict bound: never after the
 * server's own time, at most MAX_AGE_MS before it - anything else (missing, malformed, a page whose clock is off) is the
 * server's own time (docs/features/online-competitions/start-precision.md).
 */
final class ClickMoment
{
    public const int MAX_AGE_MS = 5_000;

    public static function trusted(null|string $clickedAtMs, DateTimeImmutable $now): DateTimeImmutable
    {
        if ($clickedAtMs === null || preg_match('/^\d{13}\z/', $clickedAtMs) !== 1) {
            return $now;
        }

        $ageMs = RoundClock::milliseconds($now) - (int) $clickedAtMs;

        if ($ageMs < 0 || $ageMs > self::MAX_AGE_MS) {
            return $now;
        }

        return $now->modify(sprintf('-%d milliseconds', $ageMs));
    }
}
