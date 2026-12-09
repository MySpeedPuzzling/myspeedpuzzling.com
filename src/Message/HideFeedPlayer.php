<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Hide %name% from my feed" (D8): mutes the player of a card in the feed only - never a block. The card's feed_event
 * id is posted, never a player id; the handler reads the actor.
 */
readonly final class HideFeedPlayer
{
    public function __construct(
        public string $playerId,
        public string $feedEventId,
    ) {
    }
}
