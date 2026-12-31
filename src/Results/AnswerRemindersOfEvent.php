<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\AnswerReminderState;

/**
 * Whose answers an event still waits for, and who of them can be asked by e-mail now (AnswerReminders)
 */
readonly final class AnswerRemindersOfEvent
{
    public function __construct(
        /** @var array<string, PersonWithMissingAnswers> participant id => person, by name */
        public array $people,
        /** @var array<string, DateTimeImmutable> participant id => the last e-mail, also of people who answered since */
        public array $askedAt,
        public bool $somebodyLeftSomeEmpty,
        private DateTimeImmutable $now,
    ) {
    }

    /**
     * @return array<string, PersonWithMissingAnswers> participant id => person
     */
    public function in(AnswerReminderState $state): array
    {
        return array_filter($this->people, fn (PersonWithMissingAnswers $person): bool => $person->stateAt($this->now) === $state);
    }
}
