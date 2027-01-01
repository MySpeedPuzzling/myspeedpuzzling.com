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
        // One person registers the whole pair or team there (registration.md), so who plays with whom is asked already
        public bool $registersWholeTeams = false,
    ) {
    }

    /** The others in one pair or team of it - as many as a question may name where nobody said how many a team has */
    public function partners(): int
    {
        return self::partnersOf($this->expectedTeamSize);
    }

    public static function partnersOf(null|int $expectedTeamSize): int
    {
        return min(($expectedTeamSize ?? RegistrationQuestion::MAX_PEOPLE + 1) - 1, RegistrationQuestion::MAX_PEOPLE);
    }
}
