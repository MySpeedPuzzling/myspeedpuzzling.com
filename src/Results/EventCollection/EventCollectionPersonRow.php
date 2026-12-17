<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventCollection;

use SpeedPuzzling\Web\Value\CountryCode;

/**
 * One of the chosen people as the event's team manages them. `playerId` null = masked (a private profile).
 */
readonly final class EventCollectionPersonRow
{
    public function __construct(
        public string $personId,
        public null|string $playerId,
        public null|string $playerName,
        public null|string $playerCode,
        public null|CountryCode $playerCountry,
        public null|string $playerAvatar,
    ) {
    }

    /**
     * @param array{
     *     person_id: string,
     *     player_id: null|string,
     *     player_name: null|string,
     *     player_code: null|string,
     *     player_country: null|string,
     *     player_avatar: null|string,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            personId: $row['person_id'],
            playerId: $row['player_id'],
            playerName: $row['player_name'],
            playerCode: $row['player_code'],
            playerCountry: CountryCode::fromCode($row['player_country']),
            playerAvatar: $row['player_avatar'],
        );
    }
}
