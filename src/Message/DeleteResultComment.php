<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Delete a comment (docs/features/home-feed/phase-4-comments.md "Edits and deletes"): its author any time - also opted
 * out, from "Your comments" (D-own-earlier) - or any registered owner of the result. Soft: hidden at once, the text kept
 * 30 days for moderation only.
 */
readonly final class DeleteResultComment
{
    public function __construct(
        public string $commentId,
        public string $playerId,
    ) {
    }
}
