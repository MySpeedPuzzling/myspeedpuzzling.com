<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\RoundRegistration;

/**
 * One step of RoundRegistrationSequencesTest: what is done, whom it is about, and what it says it does to their payments.
 * Everybody else's stay exactly as they are, and so do theirs unless the step names the change.
 */
readonly final class SequenceStep
{
    /**
     * @param list<string> $people player and row ids the step is about - what they paid may move between their rows
     * @param int $less at most so many of their payments go
     * @param int $more at most so many are added
     * @param bool $endsWaits a wait of theirs may end by it
     * @param bool $isTheirOwn a person's own step: under the limits, and past nobody waiting
     */
    public function __construct(
        public string $said,
        public null|object $message,
        public array $people = [],
        public int $less = 0,
        public int $more = 0,
        public bool $endsWaits = false,
        public bool $isTheirOwn = false,
    ) {
    }

    public static function nothingToDo(): self
    {
        return new self('', null);
    }
}
