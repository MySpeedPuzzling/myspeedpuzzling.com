<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

/**
 * One answer its person has changed, or a name in a pair or team registered as a whole. What it says now is in the sheet, what
 * it said before nobody keeps.
 */
readonly final class ParticipantsSheetChangedAnswer implements \JsonSerializable
{
    public function __construct(
        // Null = the name of the pair or team
        public null|string $personId,
        // Null = a name
        public null|string $questionId,
        // ISO 8601, UTC
        public string $at,
        public null|string $teamId = null,
    ) {
    }

    /**
     * @return array{personId?: string, questionId?: string, at: string, teamId?: string}
     */
    public function jsonSerialize(): array
    {
        return array_filter(['personId' => $this->personId, 'questionId' => $this->questionId, 'at' => $this->at, 'teamId' => $this->teamId], static fn (null|string $value): bool => $value !== null);
    }
}
