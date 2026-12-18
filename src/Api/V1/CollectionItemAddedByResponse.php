<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use SpeedPuzzling\Web\Results\WhoAddedPuzzle;

/**
 * Who put a puzzle on somebody's shared collection, when it was not its owner. All three null = a player the token's
 * player may not see, or an account that is gone (`formerPlayer`).
 */
final class CollectionItemAddedByResponse
{
    public function __construct(
        public null|string $playerId,
        public null|string $playerCode,
        public null|string $playerName,
        public bool $formerPlayer,
    ) {
    }

    public static function of(null|WhoAddedPuzzle $who): null|self
    {
        return $who === null ? null : new self(
            playerId: $who->playerId,
            playerCode: $who->playerCode,
            playerName: $who->playerName,
            formerPlayer: $who->isFormer,
        );
    }
}
