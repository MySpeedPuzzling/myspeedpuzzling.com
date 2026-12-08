<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Export;

use DateTimeImmutable;

/**
 * A photo the player uploaded to an event's Community tab (docs/features/data-export.md, docs/features/galleries.md
 * §4.7): the event, when, and the file itself - their own upload, so its stored original. Official photos are the
 * event's, not the player's: never in this section.
 */
readonly final class ExportableEventPhoto
{
    public const array COLUMNS = ['event_photo_id', 'event_id', 'event_name', 'event_series_name', 'uploaded_at', 'hidden_by_event', 'photo_url'];

    public function __construct(
        public string $eventPhotoId,
        public string $eventId,
        public string $eventName,
        public null|string $eventSeriesName,
        public DateTimeImmutable $uploadedAt,
        public bool $hiddenByEvent,
        public string $photoUrl,
    ) {
    }

    /**
     * @param array{event_photo_id: string, event_id: string, event_name: string, event_series_name: null|string, uploaded_at: string, hidden_by_event: bool, path: string} $row
     */
    public static function fromDatabaseRow(array $row, string $baseUrl): self
    {
        return new self(
            eventPhotoId: $row['event_photo_id'],
            eventId: $row['event_id'],
            eventName: $row['event_name'],
            eventSeriesName: $row['event_series_name'],
            uploadedAt: new DateTimeImmutable($row['uploaded_at']),
            hiddenByEvent: $row['hidden_by_event'],
            photoUrl: $baseUrl . '/' . $row['path'],
        );
    }

    /**
     * @return array<string, null|string|bool>
     */
    public function toColumns(): array
    {
        return [
            'event_photo_id' => $this->eventPhotoId,
            'event_id' => $this->eventId,
            'event_name' => $this->eventName,
            'event_series_name' => $this->eventSeriesName,
            'uploaded_at' => $this->uploadedAt->format('Y-m-d H:i:s'),
            'hidden_by_event' => $this->hiddenByEvent,
            'photo_url' => $this->photoUrl,
        ];
    }
}
