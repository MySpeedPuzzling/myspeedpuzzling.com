<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The last N UTC days up to and including today - the admin API usage page
 * (`?days=7|30|90`, anything else is 30). Days are UTC like the counters.
 */
final readonly class ApiUsageWindow
{
    // Every choice is at least 2 days, so yesterday is always inside the window (GetAdminApiUsage::summary)
    public const array CHOICES = [7, 30, 90];
    public const int DEFAULT = 30;

    private function __construct(
        public int $days,
        // Today, 00:00 UTC
        public DateTimeImmutable $today,
    ) {
    }

    public static function fromUserInput(mixed $input, DateTimeImmutable $now): self
    {
        $days = is_numeric($input) ? (int) $input : self::DEFAULT;
        $today = $now->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);

        return new self(in_array($days, self::CHOICES, true) ? $days : self::DEFAULT, $today);
    }

    /**
     * First day of the window, inclusive
     */
    public function from(): DateTimeImmutable
    {
        return $this->today->modify('-' . ($this->days - 1) . ' days');
    }

    /**
     * Every day of the window, oldest first, as Y-m-d
     *
     * @return list<string>
     */
    public function dayList(): array
    {
        $days = [];

        for ($day = $this->from(); $day <= $this->today; $day = $day->modify('+1 day')) {
            $days[] = $day->format('Y-m-d');
        }

        return $days;
    }
}
