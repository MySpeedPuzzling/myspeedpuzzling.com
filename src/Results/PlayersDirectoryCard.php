<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\UsState;

/**
 * One puzzler in the directory (docs/features/players-page/README.md, "Browse all"). Public numbers only.
 */
readonly final class PlayersDirectoryCard
{
    public function __construct(
        public string $playerId,
        public string $playerCode,
        public null|string $playerName,
        public null|CountryCode $playerCountry,
        public null|string $playerAvatar,
        // Results in the list's period and kind (PlayersDirectoryCriteria)
        public int $puzzles,
        public null|int $best500Seconds,
        public int $favoritesCount,
        public bool $competesInEvents,
        public bool $swapsPuzzles,
        public bool $onInstagram,
        // The US state (docs/features/us-states.md) - public profiles only, like the whole directory
        public null|UsState $playerState = null,
    ) {
    }

    /**
     * @param array{
     *     player_id: string,
     *     player_code: string,
     *     player_name: null|string,
     *     player_country: null|string,
     *     player_subdivision_code?: null|string,
     *     player_avatar: null|string,
     *     puzzles: int|string,
     *     best500_seconds: null|int|string,
     *     favorites_count: int|string,
     *     competes_in_events: bool,
     *     swaps_puzzles: bool,
     *     on_instagram: bool,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            playerId: $row['player_id'],
            playerCode: $row['player_code'],
            playerName: $row['player_name'],
            playerCountry: CountryCode::fromCode($row['player_country']),
            playerAvatar: $row['player_avatar'],
            puzzles: (int) $row['puzzles'],
            best500Seconds: $row['best500_seconds'] === null ? null : (int) $row['best500_seconds'],
            favoritesCount: (int) $row['favorites_count'],
            competesInEvents: $row['competes_in_events'],
            swapsPuzzles: $row['swaps_puzzles'],
            onInstagram: $row['on_instagram'],
            playerState: UsState::forCountry($row['player_country'], $row['player_subdivision_code'] ?? null),
        );
    }
}
