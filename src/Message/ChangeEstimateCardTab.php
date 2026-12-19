<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\LineUpKind;

/**
 * The player tapped Solo, Pair or Team on a puzzle page's estimate card: every puzzle page opens on it from now on
 * (docs/features/pair-team-predictions/README.md "Which tab opens").
 */
readonly final class ChangeEstimateCardTab
{
    public function __construct(
        public string $playerId,
        public LineUpKind $tab,
    ) {
    }
}
