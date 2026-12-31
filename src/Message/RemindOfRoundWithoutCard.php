<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The card that should have said "Your round starts soon" did not reach this iPhone: the ordinary push does it after all
 */
readonly final class RemindOfRoundWithoutCard
{
    public function __construct(
        public string $roundId,
        public string $playerId,
        public string $installationId,
    ) {
    }
}
