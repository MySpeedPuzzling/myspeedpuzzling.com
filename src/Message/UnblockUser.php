<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The blocker lifts one of their own blocks - named by the `user_block` row's id, never the blocked player's, so the
 * blocklist page carries no id of a player masked for the blocker (docs/features/galleries.md "As built (E3)").
 */
readonly final class UnblockUser
{
    public function __construct(
        public string $blockerId,
        public string $blockId,
    ) {
    }
}
