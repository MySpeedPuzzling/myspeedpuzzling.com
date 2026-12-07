<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\HowPuzzleLeft;

/**
 * Selected listings of the sell/swap page, sold or swapped to nobody named (docs/features/collections/bulk-actions.md).
 * Answers a SelectedPuzzlesOutcome.
 */
readonly final class MarkPuzzlesAsSoldOrSwapped
{
    /**
     * @param list<string> $puzzleIds
     * @param null|HowPuzzleLeft $howForBoth how the "Sell or swap" listings left (the confirm asks only when there are
     *     some; null = sold, like the single dialog's default)
     */
    public function __construct(
        public string $playerId,
        public array $puzzleIds,
        public null|HowPuzzleLeft $howForBoth = null,
    ) {
    }
}
