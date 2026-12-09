<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultSocial;

use DateTimeImmutable;

/**
 * One of the player's own comments on "Your comments" (My data, docs/features/home-feed/phase-4-comments.md
 * D-own-earlier) - never another player's id, name or text
 */
readonly final class MyResultComment
{
    public function __construct(
        public string $id,
        public string $timeId,
        public string $content,
        public DateTimeImmutable $createdAt,
        public null|DateTimeImmutable $editedAt,
        public null|DateTimeImmutable $deletedAt,
        public bool $isReply,
        public DateTimeImmutable $resultAt,
        // Null when the player can no longer open the result (a tracker gone private, a block, a secret puzzle)
        public null|string $puzzleName,
    ) {
    }
}
