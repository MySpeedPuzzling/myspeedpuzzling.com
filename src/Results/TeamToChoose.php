<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A team offered in the window "Who is solving with you?": one tap takes everybody in it
 */
readonly final class TeamToChoose
{
    public function __construct(
        public string $label,
        /** @var non-empty-list<PersonToChoose> everybody but the one who chooses */
        public array $people,
        /** @var non-empty-list<string> the values of those who are not on the list yet */
        public array $toAdd,
        public int $resultsTogether,
    ) {
    }

    /**
     * Those to add as one value: whoever reads it splits it as the names typed into the add form (PuzzlersGrouping::splitInputs())
     */
    public function value(): string
    {
        return implode(',', $this->toAdd);
    }
}
