<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * An admin removes a comment ("Remove", docs/features/home-feed/phase-4-comments.md D-moderators): a soft delete by the
 * moderators, recorded on the author's moderation history; a report it came from stays pending (the photo precedent).
 */
readonly final class RemoveResultCommentByModerators
{
    public function __construct(
        public string $commentId,
        public string $adminId,
        public null|string $reportId = null,
    ) {
    }
}
