<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * A round the creation wizard's Structure template generates (EventWizardStructurePlanner) - not written yet; its
 * start is the organiser's (EventWizardRoundStartsFormData).
 */
readonly final class EventWizardPlannedRound
{
    public function __construct(
        public string $name,
        public RoundCategory $category,
        public null|int $teamSize,
        public int $minutesLimit,
        // The Qualification template's stage (0-based), null for the other templates
        public null|int $stage = null,
        // The Challenges template (spws-wizard.md): the challenges this round solves, numbered per category ([3, 4] =
        // "Challenges 3 + 4", back to back); empty for the other templates
        /** @var list<int> */
        public array $challengeNumbers = [],
        // What $name says - null when the organiser typed the stage's name
        public null|GeneratedRoundName $generatedName = null,
    ) {
    }
}
