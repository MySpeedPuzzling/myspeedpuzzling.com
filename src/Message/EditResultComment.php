<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The author edits their comment within the 15-minute window (docs/features/home-feed/phase-4-comments.md "Edits and
 * deletes")
 */
readonly final class EditResultComment
{
    public function __construct(
        public string $commentId,
        public string $playerId,
        public string $text,
    ) {
    }
}
