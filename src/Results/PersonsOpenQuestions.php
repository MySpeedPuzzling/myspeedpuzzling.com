<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class PersonsOpenQuestions
{
    public function __construct(
        /** @var list<RegistrationQuestionAsked> what the organisers still wait for from them, in the organiser's order */
        public array $questions = [],
        // They left a question empty that may stay empty, and had it on their form: that is their answer
        public bool $hasLeftSomeEmpty = false,
        // One of the questions offers "I don't know yet" and they have not said it
        public bool $mayStillSayNotKnownYet = false,
    ) {
    }
}
