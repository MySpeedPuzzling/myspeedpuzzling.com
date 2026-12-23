<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RoundNameChoices;

/**
 * A round name of the file that is no round of the event, and what the import does with it - the preview's
 * "Rounds in your file" choices (participant-import-preview.md "As built: round names the event does not have").
 */
readonly final class ParticipantImportUnknownRound
{
    /**
     * @param list<int> $rows the file's rows that name it
     */
    public function __construct(
        /** RoundNameChoices::keyOf() - the `roundNames[…]` parameter */
        public string $key,
        /** As the file writes it (its first spelling) */
        public string $name,
        public array $rows,
        /** A round id of the event, RoundNameChoices::NONE, or null = nobody chose and nothing could be guessed */
        public null|string $choice,
        /** The choice is the guess (RoundNameChoices::guess()), not the organiser's */
        public bool $guessed,
    ) {
    }

    public function isChosen(): bool
    {
        return $this->choice !== null;
    }

    public function entersNobody(): bool
    {
        return $this->choice === RoundNameChoices::NONE;
    }
}
