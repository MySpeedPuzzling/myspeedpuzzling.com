<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantsSheet\Plan;

/**
 * A group that says yes to a link request: the name it is for, the player who asked, and the rows of theirs it lets go of.
 */
readonly final class SheetApproval
{
    /**
     * @param list<string> $releasedIds
     */
    public function __construct(
        public string $participantId,
        public string $playerId,
        public array $releasedIds,
    ) {
    }

    /**
     * @return non-empty-list<string>
     */
    public function participantIds(): array
    {
        return [$this->participantId, ...$this->releasedIds];
    }
}
