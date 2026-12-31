<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;

/**
 * What a person knows of a round of theirs: the day and the time on the wall where it is played, and their table. Null =
 * not known. Of an online event in UTC: its people sit in many zones.
 */
readonly final class RoundAsKnown
{
    /**
     * @param null|string $day Y-m-d
     * @param null|string $time H:i
     */
    public function __construct(
        public null|string $day,
        public null|string $time,
        public null|string $table,
    ) {
    }

    /**
     * When it begins; of a round without a time the end of its day
     */
    public function startsAt(DateTimeZone $zone): null|DateTimeImmutable
    {
        return $this->day === null ? null : new DateTimeImmutable($this->day . ' ' . ($this->time ?? '23:59'), $zone);
    }

    /**
     * @return array{day: null|string, time: null|string, table: null|string}
     */
    public function toArray(): array
    {
        return ['day' => $this->day, 'time' => $this->time, 'table' => $this->table];
    }

    /**
     * @param array{day: null|string, time: null|string, table: null|string} $stored
     */
    public static function fromArray(array $stored): self
    {
        return new self($stored['day'], $stored['time'], $stored['table']);
    }
}
