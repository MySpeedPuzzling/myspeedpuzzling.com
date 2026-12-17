<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Export;

use DateTimeImmutable;

/**
 * A puzzle the player added to the collection of an event or of a whole series (docs/features/data-export.md
 * "event_puzzles", docs/features/collections/event-collections.md) - their own entry, never who else brings it.
 */
readonly final class ExportableEventPuzzle
{
    public const array COLUMNS = ['event_puzzle_id', 'event_id', 'event_name', 'event_series_id', 'event_series_name', 'added_at'];

    public function __construct(
        public string $eventPuzzleId,
        /** Null for the collection of a whole series */
        public null|string $eventId,
        public null|string $eventName,
        public null|string $eventSeriesId,
        public null|string $eventSeriesName,
        public DateTimeImmutable $addedAt,
        public null|ExportablePuzzle $puzzle,
    ) {
    }

    /**
     * @param array{
     *     event_puzzle_id: string,
     *     event_id: null|string,
     *     event_name: null|string,
     *     event_series_id: null|string,
     *     event_series_name: null|string,
     *     added_at: string,
     * } $row
     */
    public static function fromDatabaseRow(array $row, string $uploadedAssetsBaseUrl): self
    {
        return new self(
            eventPuzzleId: $row['event_puzzle_id'],
            eventId: $row['event_id'],
            eventName: $row['event_name'],
            eventSeriesId: $row['event_series_id'],
            eventSeriesName: $row['event_series_name'],
            addedAt: new DateTimeImmutable($row['added_at']),
            puzzle: ExportablePuzzle::fromDatabaseRow($row, $uploadedAssetsBaseUrl),
        );
    }

    /**
     * @return array<string, null|string>
     */
    public function toColumns(): array
    {
        return [
            'event_puzzle_id' => $this->eventPuzzleId,
            'event_id' => $this->eventId,
            'event_name' => $this->eventName,
            'event_series_id' => $this->eventSeriesId,
            'event_series_name' => $this->eventSeriesName,
            'added_at' => $this->addedAt->format('Y-m-d H:i:s'),
        ];
    }
}
