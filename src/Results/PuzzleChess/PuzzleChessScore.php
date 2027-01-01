<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PuzzleChess;

/**
 * "3 : 2" with somebody they played one against one. Only for an account the reader may see: two typed names may be two people, and
 * "another puzzler" says nothing about who it was. A tie counts for nobody, a team has no score
 */
readonly final class PuzzleChessScore
{
    private function __construct(
        public string $playerId,
        public string $name,
        public int $mine,
        public int $theirs,
    ) {
    }

    /**
     * @param list<KeptPuzzleChessGame> $games the newest first
     *
     * @return list<self> whoever they played last is first
     */
    public static function among(array $games): array
    {
        $scores = [];

        foreach ($games as $game) {
            [$other] = $game->sides[1 - $game->readersSide];

            if (count($game->sides[0]) + count($game->sides[1]) !== 2 || $other->playerId === null || $other->name === null) {
                continue;
            }

            $before = $scores[$other->playerId] ?? new self($other->playerId, $other->name, 0, 0);
            $scores[$other->playerId] = new self(
                $before->playerId,
                $before->name,
                $before->mine + (int) ($game->winner === $game->readersSide),
                $before->theirs + (int) ($game->winner === 1 - $game->readersSide),
            );
        }

        return array_values($scores);
    }
}
