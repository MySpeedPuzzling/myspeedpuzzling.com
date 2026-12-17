<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * RealtimeKit has another name of somebody's participant now (RealtimeKitKeys) - they turned their profile private, or
 * their name changed
 */
readonly final class RecordLiveVideoMemberName
{
    public function __construct(
        public string $memberId,
        public string $name,
    ) {
    }
}
