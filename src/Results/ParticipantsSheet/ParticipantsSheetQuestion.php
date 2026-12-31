<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

use SpeedPuzzling\Web\Value\RegistrationQuestionOption;

/**
 * One of the organiser's own registration questions as a column of the participants spreadsheet and its export
 */
readonly final class ParticipantsSheetQuestion implements \JsonSerializable
{
    // How the organiser corrects an answer
    public const string EDIT_TEXT = 'text';
    public const string EDIT_LINES = 'lines';
    public const string EDIT_NUMBER = 'number';
    public const string EDIT_ONE = 'one';
    public const string EDIT_SEVERAL = 'several';

    public function __construct(
        public string $id,
        public string $label,
        // Not asked any more, its answers stay
        public bool $isAside = false,
        // One of EDIT_…, null = the answers are only read
        public null|string $edit = null,
        // Characters of a text, digits of a number
        public null|int $maxLength = null,
        /** @var list<RegistrationQuestionOption> to choose from, `yes` and `no` too; those put aside belong to old answers */
        public array $options = [],
        public bool $offersNotKnownYet = false,
        // Whom somebody named: only they can change it
        public bool $isTheirs = false,
        // The highest number the organiser takes
        public null|int $maxNumber = null,
        /** @var list<string> the rounds whose pairs or teams it is about, of the question about them alone */
        public array $teamRoundIds = [],
    ) {
    }

    /**
     * @return array{id: string, label: string, aside?: true, edit?: string, max?: int, limit?: int, options?: list<array{id: string, label: string, aside?: true}>, notKnownYet?: true, theirs?: true, teamRounds?: list<string>}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            ...($this->isAside ? ['aside' => true] : []),
            ...($this->edit !== null ? ['edit' => $this->edit] : []),
            ...($this->edit !== null && $this->maxLength !== null ? ['max' => $this->maxLength] : []),
            ...($this->edit !== null && $this->maxNumber !== null ? ['limit' => $this->maxNumber] : []),
            ...($this->edit !== null && $this->options !== [] ? ['options' => array_map(
                static fn (RegistrationQuestionOption $option): array => ['id' => $option->id, 'label' => $option->label, ...($option->isAside ? ['aside' => true] : [])],
                $this->options,
            )] : []),
            ...($this->edit !== null && $this->offersNotKnownYet ? ['notKnownYet' => true] : []),
            ...($this->isTheirs ? ['theirs' => true] : []),
            ...($this->teamRoundIds !== [] ? ['teamRounds' => $this->teamRoundIds] : []),
        ];
    }
}
