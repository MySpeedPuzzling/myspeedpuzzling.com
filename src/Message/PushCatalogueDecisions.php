<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A moderator decided a suggestion of the player: told on the phone once it has been quiet for DELAY_SECONDS, however many
 * were decided meanwhile (docs/features/mobile-apps/push-notifications.md "Decisions come together"). Every decision queues
 * one, delayed; only the one of the last decision ($notificationId) pushes, for all of them.
 */
readonly final class PushCatalogueDecisions
{
    public const int DELAY_SECONDS = 600;

    public function __construct(
        public string $playerId,
        public string $notificationId,
    ) {
    }
}
