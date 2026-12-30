<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\ClubLoanAsItWas;

/**
 * Undo of "Returned" on an organization's page of what is lent out (docs/features/undo.md)
 */
readonly final class PutClubLoanBack
{
    public function __construct(
        public string $playerId,
        public ClubLoanAsItWas $loan,
    ) {
    }
}
