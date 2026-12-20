<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\UnofficialResults;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\UnofficialResultSource;
use SpeedPuzzling\Web\Value\UnofficialResultStatus;

/**
 * An unofficial result as the hosts see it on the results desk (venue-parts.md §5) - everything, the note and a short-lived
 * link to the photo included. The hosts see the organiser's view: no blocklist, no masking (they run the event).
 */
readonly final class HostUnofficialResult
{
    /**
     * @param list<string> $names
     */
    public function __construct(
        public string $id,
        public array $names,
        public null|int $seconds,
        public null|int $piecesPlaced,
        public null|int $missingPieces,
        public null|string $note,
        public null|string $photoUrl,
        public UnofficialResultSource $source,
        public UnofficialResultStatus $status,
        public bool $onTheList,
        public null|string $accountName,
        public DateTimeImmutable $updatedAt,
        public null|string $decidedByName,
    ) {
    }

    public function isWaiting(): bool
    {
        return $this->status === UnofficialResultStatus::Waiting;
    }
}
