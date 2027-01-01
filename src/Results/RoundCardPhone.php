<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PushPlatform;

/**
 * Where a change of a round's card can be sent (GetRoundCardPhones)
 */
readonly final class RoundCardPhone
{
    public function __construct(
        public PushPlatform $platform,
        // LiveCardToken on an iPhone, PushDevice on Android
        public string $targetId,
        public string $playerId,
        // An iPhone whose card of this round has no token here: it has none, or it told us of none. Only a start reaches it
        public bool $onlyStarts,
    ) {
    }
}
