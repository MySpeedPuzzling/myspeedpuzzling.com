<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\EscalationSubject;

/**
 * "Not sure" (docs/features/moderation-escalation.md): a moderator passes an item of a review queue to the team.
 * From then on only an admin decides it; moderators still see it, marked "With the team".
 */
readonly final class EscalateModerationItem implements SerializedByLock
{
    public function __construct(
        public string $escalationId,
        public EscalationSubject $subject,
        public string $subjectId,
        public string $moderatorId,
        // What made it unclear - optional
        public null|string $note,
    ) {
    }

    /**
     * Two moderators pressing it at once must not both open an escalation.
     */
    public function lockKey(): string
    {
        return 'moderation-escalation-' . $this->subject->value . '-' . strtolower($this->subjectId);
    }
}
