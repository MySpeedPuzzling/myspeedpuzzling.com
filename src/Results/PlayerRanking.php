<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class PlayerRanking
{
    public function __construct(
        public string $playerId,
        public int $rank,
        public int $totalPlayers,
        public string $puzzleId,
        public string $puzzleName,
        public string $manufacturerName,
        public int $piecesCount,
        public int $time,
        public null|string $puzzleImage,
        public null|float $puzzleImageRatio,
        // Players with a longer best time than this one - of GetRanking::ofPuzzleForPlayer() only, null elsewhere
        public null|int $slowerPlayers = null,
        /** @var list<int> everybody's best time, fastest first - of GetRanking::ofPuzzleForPlayer() only */
        public array $boardTimes = [],
    ) {
    }

    /**
     * @param array{
     *     player_id: string,
     *     rank: int,
     *     total_players: int,
     *     time: int,
     *     puzzle_id: string,
     *     puzzle_name: string,
     *     pieces_count: int,
     *     puzzle_image: null|string,
     *     puzzle_image_ratio: null|string,
     *     manufacturer_name: string,
     *     slower_players?: int,
     *     board_times?: string,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            playerId: $row['player_id'],
            rank: $row['rank'],
            totalPlayers: $row['total_players'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            manufacturerName: $row['manufacturer_name'],
            piecesCount: $row['pieces_count'],
            time: $row['time'],
            puzzleImage: $row['puzzle_image'],
            puzzleImageRatio: $row['puzzle_image_ratio'] !== null ? (float) $row['puzzle_image_ratio'] : null,
            slowerPlayers: $row['slower_players'] ?? null,
            boardTimes: isset($row['board_times']) ? array_map(intval(...), explode(',', $row['board_times'])) : [],
        );
    }
}
