<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;

/**
 * One of the viewer's own times of a puzzle that waits for verification - its line in the viewer's card on the puzzle page
 * (GetMyWaitingTimes): it has no place and is in no number, the best and the chart included
 */
readonly final class MyWaitingTime
{
    public function __construct(
        public string $timeId,
        public int $seconds,
        // 1 = alone
        public int $groupSize,
        public null|DateTimeImmutable $finishedAt,
        public DatePrecision $datePrecision,
    ) {
    }

    /**
     * @return 'solo'|'duo'|'group' the tab of the puzzle page it belongs to
     */
    public function category(): string
    {
        return match (true) {
            $this->groupSize <= 1 => 'solo',
            $this->groupSize === 2 => 'duo',
            default => 'group',
        };
    }

    /**
     * @param array{time_id: string, seconds_to_solve: int, puzzlers_count: int, finished_at: null|string, finished_at_precision: null|string} $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            timeId: $row['time_id'],
            seconds: $row['seconds_to_solve'],
            groupSize: $row['puzzlers_count'],
            finishedAt: $row['finished_at'] !== null ? new DateTimeImmutable($row['finished_at']) : null,
            datePrecision: DatePrecision::ofStored($row['finished_at_precision']),
        );
    }
}
