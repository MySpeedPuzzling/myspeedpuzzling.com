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
        // As a change of it says it (SheetAnswerValue)
        public null|string $value = null,
        // Of the question about the pair or team alone
        public null|ParticipantsSheetWantedTeam $wants = null,
    ) {
    }

    /**
     * @return array{state: string, text?: string, value?: string, wants?: ParticipantsSheetWantedTeam} value only where the text does not say it (an option, yes / no)
     */
    public function jsonSerialize(): array
    {
        if ($this->state !== RegistrationAnswerState::Answered) {
            return ['state' => $this->state->value];
        }

        return [
            'state' => $this->state->value,
            'text' => $this->text,
            ...($this->value !== null && $this->value !== '=' . $this->text ? ['value' => $this->value] : []),
            ...($this->wants !== null ? ['wants' => $this->wants] : []),
        ];
    }
}
