<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A round one of the organiser's own questions is about
 */
readonly final class RegistrationQuestionRound
{
    public function __construct(
        public string $id,
        public string $name,
        public null|GeneratedRoundName $generatedName,
        public RoundCategory $category,
        // Null: nobody said how many a team has, or it has none
        public null|int $expectedTeamSize,
    ) {
    }
}
