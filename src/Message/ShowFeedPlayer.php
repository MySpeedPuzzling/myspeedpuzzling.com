<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Show again" in Customize feed → Hidden players, or the toast's Undo after "Hide %name%". By the hidden list's
 * position (the list never shows a private player's id) or by the feed_event id the player was hidden from.
 */
readonly final class ShowFeedPlayer
{
    public function __construct(
        public string $playerId,
        public null|int $position = null,
        public null|string $feedEventId = null,
    ) {
    }
}
