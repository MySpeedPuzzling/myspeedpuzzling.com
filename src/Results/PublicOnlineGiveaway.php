<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A giveaway as everybody sees it (GetPublicOnlineGiveaways)
 */
readonly final class PublicOnlineGiveaway
{
    /**
     * @param list<PublicOnlineGiveawayWinner> $winners
     */
    public function __construct(
        public string $giveawayId,
        public string $title,
        public null|string $organizationName,
        public array $winners,
    ) {
    }
}
