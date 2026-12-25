<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultsImport;

use SpeedPuzzling\Web\Value\RoundResultStatus;
use SpeedPuzzling\Web\Value\TimeGap;

/**
 * One team of an event's preview, ranked exactly as the round's results page ranks the organizer's results
 * (GetRoundResults::order()).
 */
readonly final class PreviewResultRow
{
    public function __construct(
        public string $teamName,
        public int $teamSize,
        public RoundResultStatus $status,
        public null|int $seconds,
        public null|int $piecesPlaced,
        public null|int $rank,
        // Null for a team without a place, as on the round's page
        public null|TimeGap $gap,
        // The sheet's row; 0 for a team kept because it is claimed
        public int $line,
        // Gone from the sheet, kept because somebody claimed it (P4)
        public bool $keptClaimed = false,
    ) {
    }
}
