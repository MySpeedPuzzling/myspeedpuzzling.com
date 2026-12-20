<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * DeleteOnlineMediaOfParticipantHandler's answer: of the participant's evidence rows found, how many went (object and
 * row), how many failed (the store refused or did not answer - the row stays, the same call tries again) and how many
 * were skipped (a store that is not configured here - the second one, the own bucket: the row stays, logged as an error,
 * and the deletion is not complete); plus objects under the
 * participant's prefixes that had no row any more (an upload that arrived after its row was gone) and were deleted.
 */
readonly final class DeletedParticipantOnlineMedia
{
    public function __construct(
        public string $participantId,
        public int $found,
        public int $deleted,
        public int $failed,
        public int $skipped,
        public int $leftoverObjectsDeleted,
    ) {
    }

    public function isComplete(): bool
    {
        return $this->failed === 0 && $this->skipped === 0;
    }

    /**
     * @return array{participantId: string, found: int, deleted: int, failed: int, skipped: int, leftoverObjectsDeleted: int, complete: bool}
     */
    public function toArray(): array
    {
        return [
            'participantId' => $this->participantId,
            'found' => $this->found,
            'deleted' => $this->deleted,
            'failed' => $this->failed,
            'skipped' => $this->skipped,
            'leftoverObjectsDeleted' => $this->leftoverObjectsDeleted,
            'complete' => $this->isComplete(),
        ];
    }
}
