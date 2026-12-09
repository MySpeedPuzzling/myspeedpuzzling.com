<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * "Send feedback moved here" - the one-time hint under the header's new feedback icon (phase 1b, Decisions 3): the old
 * topbar text link left, so signed-in players on the web are told once per browser, for two weeks after the deploy.
 * UNTIL is set to the deploy + 14 days at merge; the hint and this class go in the follow-up listed in docs/TODO.md.
 */
final readonly class FeedbackMovedHint
{
    public const string UNTIL = '2026-12-31 23:59:59';

    public static function isShownAt(DateTimeImmutable $now): bool
    {
        return $now < new DateTimeImmutable(self::UNTIL, $now->getTimezone());
    }
}
