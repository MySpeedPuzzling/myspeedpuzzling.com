<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * One side of a loan or a sale in a player's own history (lending, sold/swapped). Both sides know each other, so a private
 * player is named all the same - only their face, country, profile and player card are closed: the queries read neither
 * picture nor country then. Somebody without an account is the name the player typed, nothing else.
 */
readonly final class HistoryPerson
{
    public function __construct(
        public null|string $playerId,
        public string $name,
        public null|CountryCode $playerCountry = null,
        public null|string $playerAvatar = null,
        public bool $isPrivate = false,
    ) {
    }

    /** @return ($playerId is null ? ($typedName is null ? null : self) : self) */
    public static function of(
        null|string $playerId,
        null|string $playerName,
        null|string $playerCode,
        null|string $playerCountry,
        null|string $playerAvatar,
        bool $isPrivate,
        null|string $typedName,
    ): null|self {
        if ($playerId === null) {
            return $typedName === null ? null : new self(null, $typedName);
        }

        return new self(
            playerId: $playerId,
            name: PlayerDisplayName::orNull($playerName, $playerCode) ?? $typedName ?? '',
            playerCountry: CountryCode::fromCode($playerCountry),
            playerAvatar: $playerAvatar,
            isPrivate: $isPrivate,
        );
    }

    public function is(string $playerId): bool
    {
        return $this->playerId !== null && strtolower($this->playerId) === strtolower($playerId);
    }
}
