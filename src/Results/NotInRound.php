<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A person of the event looked for at the check-in of a round they have no place in (CompetitionCheckIn)
 */
readonly final class NotInRound
{
    public function __construct(
        public string $participantId,
        public string $name,
        // They wait for this round
        public null|int $waitlistPosition,
        /** @var list<string> the rounds they have a place in */
        public array $roundNames,
        // What is asked before they get a place here (RoundPlacesToGive::question()) - null: nothing to ask
        public null|TranslatableMessage $question = null,
        // ... as a whole pair or team, which gets all its places at once
        public null|RoundCategory $wholeTeam = null,
        /** @var list<string> its name and whom they wrote down */
        public array $waitsWith = [],
    ) {
    }
}
