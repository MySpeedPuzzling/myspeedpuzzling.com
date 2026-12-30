<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

use SpeedPuzzling\Web\Value\RegistrationAnswerState;

/**
 * What a person answered to one of the organiser's own registration questions, for the event's organisers only
 */
readonly final class ParticipantsSheetAnswer implements \JsonSerializable
{
    public function __construct(
        public RegistrationAnswerState $state,
        // As it is read; empty unless answered
        public string $text = '',
    ) {
    }

    /**
     * @return array{state: string, text?: string}
     */
    public function jsonSerialize(): array
    {
        return ['state' => $this->state->value, ...($this->state === RegistrationAnswerState::Answered ? ['text' => $this->text] : [])];
    }
}
