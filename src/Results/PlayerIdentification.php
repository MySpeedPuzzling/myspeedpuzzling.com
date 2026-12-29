<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;

readonly final class PlayerIdentification
{
    public function __construct(
        public string $playerId,
        public string $playerCode,
        public null|string $playerName,
        public null|CountryCode $playerCountry,
        public null|string $playerAvatar = null,
        // Hidden from the current viewer (PrivateProfileAccess) - only where the query selects it
        public bool $isPrivate = false,
        // The town of their public profile, null for a private player - only where the query selects it
        public null|string $playerCity = null,
    ) {
    }

    /**
     * @param array{
     *     player_id: string,
     *     player_code: string,
     *     player_name: null|string,
     *     player_country: null|string,
     *     player_avatar?: null|string,
     *     is_private?: bool,
     *     player_city?: null|string,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            playerId: $row['player_id'],
            playerCode: $row['player_code'],
            playerName: $row['player_name'],
            playerCountry: CountryCode::fromCode($row['player_country']),
            playerAvatar: $row['player_avatar'] ?? null,
            isPrivate: $row['is_private'] ?? false,
            playerCity: $row['player_city'] ?? null,
        );
    }
}
