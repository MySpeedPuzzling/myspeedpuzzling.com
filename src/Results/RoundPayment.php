<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * One payment for one round, as the organiser noted it (docs/features/competitions-management/registration.md "Payments")
 */
readonly final class RoundPayment
{
    public function __construct(
        // The CompetitionRoundRegistration that holds it - or the CompetitionTeamRegistration ($isOfTeam)
        public string $id,
        // The round it was noted for - null: that round was deleted, or they had none yet
        public null|string $roundId,
        public DateTimeImmutable $paidAt,
        // Paid once for a whole pair or team (CompetitionRound::$registersWholeTeams), nobody's own
        public bool $isOfTeam = false,
    ) {
    }
}
