<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use DateTimeInterface;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;

readonly final class StopwatchDetail
{
    public int $interval;

    public function __construct(
        public string $stopwatchId,
        public int $totalSeconds,
        public DateTimeInterface $lastStart,
        public null|DateTimeInterface $lastEnd,
        public StopwatchStatus $status,
        public null|string $puzzleId,
        public null|string $puzzleName,
        public null|string $name,
        // The clock's now, from the query - a result reads no clock; a running lap counts up to it
        DateTimeInterface $now,
        // Finished laps to the millisecond, so the stopwatch page goes on from exactly what it showed
        public int $totalMilliseconds = 0,
        public null|string $puzzleImage = null,
        public null|int $puzzlePiecesCount = null,
        public null|string $manufacturerName = null,
        // When the first lap started - a stopwatch without a name or puzzle is called by that day
        public null|DateTimeInterface $firstStart = null,
        // Laps so far - the page's Stop and Continue name the lap they were tapped on (stopwatch_sync.js)
        public int $lapCount = 0,
        // When one that never ran was prepared, null when its id does not say
        public null|DateTimeInterface $preparedAt = null,
        public StopwatchKind $kind = StopwatchKind::Own,
        // Everybody at their own pace: the stopwatch they all started with (the owner's own one), null for any other
        public null|string $partyId = null,
        // Their place on its list, null for its owner
        public null|string $partyPersonId = null,
    ) {
        $interval = $totalSeconds;

        if ($lastEnd === null) {
            // A common start lies some seconds after the tap: until then it stands at 0:00
            $interval += max(0, $now->getTimestamp() - $lastStart->getTimestamp());
        }

        $this->interval = $interval;
    }

    /**
     * Is its time one the player can compare with solo times
     *
     * @param bool $hasPeople is anybody else on its list
     */
    public function isSoloTime(bool $hasPeople): bool
    {
        return $hasPeople === false || $this->kind->isOneResult() === false;
    }

    /**
     * When the player last worked on it: the last Stop, or the last Start while it runs. One that never ran: when it was
     * prepared
     */
    public function lastActivity(): DateTimeInterface
    {
        return $this->status === StopwatchStatus::NotStarted ? $this->day() : $this->lastEnd ?? $this->lastStart;
    }

    /**
     * The day it is called by when it has no name and no puzzle
     */
    public function day(): DateTimeInterface
    {
        return $this->firstStart ?? $this->preparedAt ?? $this->lastStart;
    }

    /**
     * @param array{
     *     stopwatch_id: string,
     *     total_seconds: null|int|float|string,
     *     last_start_time: null|string,
     *     last_end_time: null|string,
     *     status: string,
     *     puzzle_id: null|string,
     *     puzzle_name: null|string,
     *     stopwatch_name: null|string,
     *     puzzle_image?: null|string,
     *     puzzle_pieces_count?: null|int,
     *     manufacturer_name?: null|string,
     *     first_start_time?: null|string,
     *     lap_count?: int,
     *     prepared_at?: null|string,
     *     kind: string,
     *     party_id?: null|string,
     *     party_person_id?: null|string,
     *     ...
     * } $row
     */
    public static function fromDatabaseRow(array $row, DateTimeImmutable $now): self
    {
        $lastStart = $now;
        if ($row['last_start_time'] !== null) {
            // Postgres prints the milliseconds of a lap (stored since 2026-10-12) only when there are some
            $lastStart = new DateTimeImmutable($row['last_start_time']);
        }

        $lastEnd = null;
        if ($row['last_end_time'] !== null) {
            $lastEnd = new DateTimeImmutable($row['last_end_time']);
        }

        $totalMilliseconds = 0;
        if ($row['total_seconds'] !== null) {
            $totalMilliseconds = (int) round((float) $row['total_seconds'] * 1000);
        }

        return new self(
            stopwatchId: $row['stopwatch_id'],
            // Whole seconds cut off, never rounded up - the stopwatch shows them that way
            totalSeconds: intdiv($totalMilliseconds, 1000),
            lastStart: $lastStart,
            lastEnd: $lastEnd,
            status: StopwatchStatus::from($row['status']),
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            name: $row['stopwatch_name'],
            now: $now,
            totalMilliseconds: $totalMilliseconds,
            puzzleImage: $row['puzzle_image'] ?? null,
            puzzlePiecesCount: $row['puzzle_pieces_count'] ?? null,
            manufacturerName: $row['manufacturer_name'] ?? null,
            firstStart: isset($row['first_start_time']) ? new DateTimeImmutable($row['first_start_time']) : null,
            lapCount: $row['lap_count'] ?? 0,
            preparedAt: isset($row['prepared_at']) ? new DateTimeImmutable($row['prepared_at']) : null,
            kind: StopwatchKind::from($row['kind']),
            partyId: $row['party_id'] ?? null,
            partyPersonId: $row['party_person_id'] ?? null,
        );
    }
}
