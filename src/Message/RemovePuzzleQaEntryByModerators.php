<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * An admin removes a question, answer or tip ("Remove", D-moderators): a soft delete by the moderators, recorded on the
 * author's moderation history.
 */
readonly final class RemovePuzzleQaEntryByModerators
{
    public function __construct(
        public string $entryId,
        public string $adminId,
        public null|string $reportId = null,
    ) {
    }
}
