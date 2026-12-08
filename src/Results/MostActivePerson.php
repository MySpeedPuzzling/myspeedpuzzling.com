<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;

/**
 * One person in the Community page's Most active list of one period (docs/features/home-feed/phase-1-community.md):
 * their finished results in the period (solo and every pair/team result they took part in), the pieces, and for the
 * two recent periods chips for their moments inside it. A summary of a person, never single results.
 */
readonly final class MostActivePerson
{
    public const int CHIPS = 2;

    /**
     * @param list<PlayerMomentChip> $chips the most notable first, at most CHIPS
     */
    public function __construct(
        public string $playerId,
        public string $playerCode,
        public null|string $playerName,
        public null|CountryCode $playerCountry,
        public null|string $playerAvatar,
        // Equal counts and pieces share a rank (1, 2, 2, 4)
        public int $rank,
        public int $puzzles,
        public int $pieces,
        public array $chips,
    ) {
    }

    /**
     * @param array{
     *     player_id: string,
     *     player_code: string,
     *     player_name: null|string,
     *     player_country: null|string,
     *     player_avatar: null|string,
     *     list_rank: int|string,
     *     puzzles: int|string,
     *     pieces: int|string,
     *     moments: null|string,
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
            rank: (int) $row['list_rank'],
            puzzles: (int) $row['puzzles'],
            pieces: (int) $row['pieces'],
            chips: $row['moments'] === null ? [] : PlayerMomentChip::mostNotable(PlayerMomentChip::listFromJson($row['moments']), self::CHIPS),
        );
    }
}
