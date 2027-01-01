<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Export;

use SpeedPuzzling\Web\Results\PuzzleChess\KeptPuzzleChessGame;
use SpeedPuzzling\Web\Results\PuzzleChess\PuzzleChessPersonInGame;

/**
 * A kept game of puzzle chess in the player's own download (docs/features/data-export.md "Puzzle chess")
 */
readonly final class ExportablePuzzleChessGame
{
    // The list in the JSON and the XML, and the sheet in the XLSX
    public const string ELEMENT = 'puzzle_chess_games';

    public const array COLUMNS = [
        'game_id',
        'started_at',
        'ended_at',
        'puzzle_id',
        'puzzle_name',
        'brand_name',
        'pieces_count',
        'my_side',
        'other_side',
        'my_side_seconds',
        'other_side_seconds',
        'winner',
        'result_id',
    ];

    public function __construct(
        private KeptPuzzleChessGame $game,
    ) {
    }

    /**
     * @return array<value-of<self::COLUMNS>, null|string|int>
     */
    public function toArray(): array
    {
        $mine = $this->game->readersSide;
        $other = 1 - $mine;

        return [
            'game_id' => $this->game->gameId,
            'started_at' => $this->game->startedAt->format('Y-m-d H:i:s'),
            'ended_at' => $this->game->endedAt->format('Y-m-d H:i:s'),
            'puzzle_id' => $this->game->puzzle?->puzzleId,
            'puzzle_name' => $this->game->puzzle?->name,
            'brand_name' => $this->game->puzzle?->brandName,
            'pieces_count' => $this->game->puzzle?->piecesCount,
            'my_side' => self::names($this->game->sides[$mine]),
            'other_side' => self::names($this->game->sides[$other]),
            'my_side_seconds' => $this->game->seconds[$mine],
            'other_side_seconds' => $this->game->seconds[$other],
            'winner' => match ($this->game->winner) {
                null => 'tie',
                $mine => 'my_side',
                default => 'other_side',
            },
            'result_id' => $this->game->solvedTimeId,
        ];
    }

    /**
     * @param list<PuzzleChessPersonInGame> $people
     */
    private static function names(array $people): string
    {
        return implode(', ', array_map(static fn (PuzzleChessPersonInGame $person): string => $person->name ?? 'another puzzler', $people));
    }
}
