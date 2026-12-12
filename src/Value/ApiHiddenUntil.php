<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * `hidden_until` of API v1 (docs/features/hidden-results.md §4): an ISO 8601 date-time **with its offset**
 * (`2026-12-14T10:00:00+01:00`, `…Z`) - the instant a hidden result is shown. Without an offset it is no instant: the
 * API never guesses a zone, so `2026-12-14T10:00:00` is refused (PHP would read it in the server's zone silently). The
 * window (≥ 1 minute ahead, ≤ 90 days) is HiddenUntil's, never checked here.
 */
final readonly class ApiHiddenUntil
{
    private const string PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})$/';

    /**
     * Null for anything that is not a date-time with an offset (or names a day or time that does not exist).
     */
    public static function instantOf(string $input): null|DateTimeImmutable
    {
        $input = trim($input);

        if (preg_match(self::PATTERN, $input) !== 1) {
            return null;
        }

        try {
            $instant = new DateTimeImmutable($input);
        } catch (\Exception) {
            return null;
        }

        // 2026-02-30 or 25:00 are parsed (rolled over) with a warning - not a moment anybody meant
        $errors = DateTimeImmutable::getLastErrors();

        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $instant;
    }
}
