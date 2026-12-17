<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Somebody's participant was deleted at RealtimeKit (RemoveFromLiveVideo) - the next key makes a new one
 */
readonly final class ForgetLiveVideoMember
{
    public function __construct(
        public string $memberId,
    ) {
    }
}
