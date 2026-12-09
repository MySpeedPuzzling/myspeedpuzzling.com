<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\ParticipantNameOrder;
use SpeedPuzzling\Web\Value\ParticipantNamesShown;

/**
 * How public pages show an event's participant names (docs/features/competitions-management/
 * participant-names-privacy.md) - null = full names. Touches only the competition row (like
 * ChangeParticipantClaimPolicy), so it needs no participants lock; names stay stored in full.
 */
readonly final class ChangeParticipantNames
{
    public function __construct(
        public string $competitionId,
        public null|ParticipantNamesShown $shown,
        public ParticipantNameOrder $order,
    ) {
    }
}
