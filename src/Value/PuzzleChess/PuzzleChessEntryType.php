<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\PuzzleChess;

/**
 * What an entry of a game's list says (docs/features/puzzle-chess.md "The list")
 */
enum PuzzleChessEntryType: string
{
    case Start = 'start';
    case Turn = 'turn';
    case Pause = 'pause';
    case Go = 'go';
    case Back = 'back';
    case Finish = 'finish';
    case Out = 'out';
    case NoLimit = 'nolimit';
    case Drop = 'drop';
    case Alone = 'alone';

    public function endsAStretch(): bool
    {
        return in_array($this, [self::Turn, self::Pause, self::Out], true);
    }

    public function isAllowedIn(PuzzleChessState $state): bool
    {
        return match ($this) {
            self::Start => $state === PuzzleChessState::Ready,
            self::Turn, self::Pause, self::Out => $state === PuzzleChessState::Running,
            self::Go, self::Back, self::Finish => $state === PuzzleChessState::Paused,
            self::NoLimit => $state === PuzzleChessState::Out,
            self::Drop, self::Alone => in_array($state, [PuzzleChessState::Finished, PuzzleChessState::Dropped], true) === false,
        };
    }
}
