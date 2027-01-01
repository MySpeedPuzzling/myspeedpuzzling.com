<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionRound;

/**
 * One of the organiser's own questions as a page shows it: with the rounds it is about, to call them by their names
 */
readonly final class RegistrationQuestionAsked
{
    public function __construct(
        public RegistrationQuestion $question,
        /** @var list<RegistrationQuestionRound> by start */
        public array $rounds = [],
        // Somebody registered before that never saw it
        public null|DateTimeImmutable $createdAt = null,
        // A "Pair or team" question of a round where one person registers all of them: nobody is asked it there
        public bool $isReplacedByWholeTeams = false,
    ) {
    }
}
