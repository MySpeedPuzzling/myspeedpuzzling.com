<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;

/**
 * Write the membership_day rows of one past UTC day (docs/features/membership-days.md) - the daily cron asks for
 * yesterday. Safe to repeat: a player already recorded for the day is skipped.
 */
readonly final class RecordMembershipDays
{
    public function __construct(
        // Midnight UTC of the day to record
        public DateTimeImmutable $day,
    ) {
    }
}
