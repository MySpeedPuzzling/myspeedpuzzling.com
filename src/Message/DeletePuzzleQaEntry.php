<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The author deletes their own question, answer or tip - a soft delete (kept 30 days for moderation only).
 */
readonly final class DeletePuzzleQaEntry
{
    public function __construct(
        public string $entryId,
        public string $playerId,
    ) {
    }
}
