<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionSource;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionStatus;

/**
 * A card of the "Boxes" queue (GetPuzzleBoxSuggestions).
 */
readonly final class PuzzleBoxCard
{
    /**
     * @param list<string> $puzzleIds As they are now
     * @param list<PuzzleBoxSuggestionSource> $sources Those that hold for the puzzles as they are now (PuzzleBoxEvidence)
     */
    public function __construct(
        public string $id,
        public PuzzleBoxSuggestionStatus $status,
        public DateTimeImmutable $suggestedAt,
        public array $puzzleIds,
        public array $sources,
        public int $players,
    ) {
    }

    public function isPending(): bool
    {
        return $this->status === PuzzleBoxSuggestionStatus::Pending;
    }

    /**
     * Why these puzzles are on one card, in the moderators' English.
     *
     * @return list<string>
     */
    public function reasons(): array
    {
        $reasons = [];

        if ($this->players > 0) {
            $reasons[] = $this->players === 1 ? 'Suggested by a player' : sprintf('Suggested by %d players', $this->players);
        }

        foreach ($this->sources as $source) {
            $reason = match ($source) {
                PuzzleBoxSuggestionSource::PuzzleNames => 'The names say there are more in the box',
                PuzzleBoxSuggestionSource::BoxText => 'The photo of the box says there are more inside',
                PuzzleBoxSuggestionSource::OtherBarcodes => 'Each has a barcode of its own next to the shared one',
                PuzzleBoxSuggestionSource::LeftOut => 'Left out of another box',
                PuzzleBoxSuggestionSource::Player, PuzzleBoxSuggestionSource::DuplicateReport => null,
            };

            if ($reason !== null) {
                $reasons[] = $reason;
            }
        }

        return $reasons;
    }
}
