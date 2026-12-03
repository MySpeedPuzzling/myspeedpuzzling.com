<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\PushCategory;

/**
 * One push category on, the player's other switches untouched (EditPushSettings saves the whole page), never over a
 * switch the player turned off themselves - the soft ask after a saved time turns on the followed puzzlers' times (docs/features/mobile-apps/push-notifications.md
 * "Asking for permission").
 */
readonly final class SwitchOnPushCategory
{
    public function __construct(
        public string $playerId,
        public PushCategory $category,
    ) {
    }
}
