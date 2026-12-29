<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What somebody sent to the organiser's own questions, read against what they are asked (RegistrationOwnQuestions)
 */
readonly final class RegistrationOwnAnswersRead
{
    public function __construct(
        // To be kept: only questions they are asked, each as RegistrationQuestion::read() left it
        public RegistrationOwnAnswers $answers = new RegistrationOwnAnswers(),
        /** @var array<string, RegistrationQuestionRefusal> question id => what is wrong */
        public array $refusals = [],
    ) {
    }
}
