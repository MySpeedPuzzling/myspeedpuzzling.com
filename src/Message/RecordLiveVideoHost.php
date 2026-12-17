<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The random id a moderator or host carries in the event's live video rooms (LiveVideoHost) - the first time they ask
 * for a key there
 */
readonly final class RecordLiveVideoHost
{
    public function __construct(
        public string $hostId,
        public string $competitionId,
        public string $playerId,
        public string $publicId,
    ) {
    }
}
