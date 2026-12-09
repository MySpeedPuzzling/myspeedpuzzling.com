<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

/**
 * A person on a feed card: the actor or a member of a pair/team. A member private for the viewer carries no id at all
 * (memory "masked rows must carry no player id"): the template shows "#"-less "Hidden Puzzler" and links nowhere.
 */
readonly final class FeedMember
{
    public function __construct(
        public null|string $playerId,
        public null|string $playerName,
        public null|string $playerCode,
        public null|string $playerAvatar,
        public null|string $playerCountry,
        public bool $isPrivate,
    ) {
    }

    public static function masked(): self
    {
        return new self(null, null, null, null, null, true);
    }
}
