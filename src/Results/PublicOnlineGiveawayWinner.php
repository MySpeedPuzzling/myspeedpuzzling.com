<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A giveaway's winner as everybody sees them: the name of the official results, a profile only when the viewer may see
 * it, the prize (null = still choosing)
 */
readonly final class PublicOnlineGiveawayWinner
{
    public function __construct(
        public string $name,
        public null|string $playerId,
        public bool $opensPlayerCard,
        public null|string $prize,
    ) {
    }
}
