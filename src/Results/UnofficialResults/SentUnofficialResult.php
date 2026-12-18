<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\UnofficialResults;

use SpeedPuzzling\Web\Value\UnofficialResultStatus;

/**
 * One of the sender's own unofficial results, for the venue's "Send your time" page (venue-parts.md §5 "Steps"): the
 * answer is seen there
 */
readonly final class SentUnofficialResult
{
    /**
     * @param list<string> $names
     */
    public function __construct(
        public string $id,
        public string $roundId,
        public string $roundName,
        public string $competitionName,
        public array $names,
        public null|int $seconds,
        public null|int $piecesPlaced,
        public null|string $note,
        public bool $hasPhoto,
        public UnofficialResultStatus $status,
        // The window is still open - it can be changed while not accepted
        public bool $windowOpen,
    ) {
    }

    public function canChange(): bool
    {
        return $this->windowOpen && $this->status !== UnofficialResultStatus::Accepted;
    }
}
