<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultSocial;

/**
 * One row of "Who applauded" (the viewer first, then their favourites, then newest) - only players the viewer may see by name (GetResultReactions::applauders()); a private
 * applauder is never a row, only counted for the closing line.
 */
readonly final class Reactor
{
    public function __construct(
        public string $playerId,
        public null|string $playerName,
        public string $playerCode,
        public null|string $playerAvatar,
        public null|string $playerCountry,
        // The viewer's own row - listed first as "You"
        public bool $isViewer = false,
        // One of the viewer's favourites - listed right after "You", with the favourite star
        public bool $followed = false,
    ) {
    }
}
