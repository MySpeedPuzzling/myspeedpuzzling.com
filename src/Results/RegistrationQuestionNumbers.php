<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The counts under a question in the registration settings: the people who have a spot, and apart from them those on the waitlist
 */
readonly final class RegistrationQuestionNumbers
{
    public function __construct(
        public RegistrationQuestionCounts $going,
        public RegistrationQuestionCounts $waiting,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->going->people + $this->waiting->people === 0;
    }
}
