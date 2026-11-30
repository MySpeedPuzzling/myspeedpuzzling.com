<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Back to moderators" (docs/features/moderation-escalation.md): an admin hands an item a moderator was not sure about
 * back to the queue, with a note the moderators read on it - a hint how to decide it.
 */
readonly final class ReturnEscalationToModerators
{
    public function __construct(
        public string $escalationId,
        public string $adminId,
        public string $note,
    ) {
    }
}
