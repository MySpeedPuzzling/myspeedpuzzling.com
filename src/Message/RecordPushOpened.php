<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A signed-in player's page request carried `?pushed=<sent_push id>` - the tap of a push (PushOpenedSubscriber,
 * docs/features/mobile-apps/push-notifications.md "Opens").
 */
readonly final class RecordPushOpened
{
    public function __construct(
        public string $sentPushId,
        public string $userId,
    ) {
    }
}
