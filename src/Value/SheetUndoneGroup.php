<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The step a group takes back - the page's own ids of the change set and of the group in it. Sent only with the undo of
 * an approved link request (Services\ParticipantsSheet\Undo\ApprovalUndo).
 */
readonly final class SheetUndoneGroup
{
    public function __construct(
        public string $changesetId,
        public string $groupId,
    ) {
    }

    /**
     * @return array{changeset: string, group: string}
     */
    public function toArray(): array
    {
        return ['changeset' => $this->changesetId, 'group' => $this->groupId];
    }
}
