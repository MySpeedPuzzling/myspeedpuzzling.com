<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A participant RealtimeKit just made (RealtimeKitApi::addParticipant()): its id at RealtimeKit and its first key
 */
final readonly class RealtimeKitParticipant
{
    public function __construct(
        public string $id,
        #[\SensitiveParameter]
        public string $key,
    ) {
    }
}
