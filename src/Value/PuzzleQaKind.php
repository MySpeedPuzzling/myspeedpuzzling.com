<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a puzzle_qa_entry row is (docs/features/home-feed/phase-5-puzzle-qa.md "Data"): a question about a puzzle, an
 * answer under one, or a player's tip on the puzzle. One table for the three - they share moderation, the visibility
 * predicate, the merge move, the Helpful mark and the account-deletion step.
 */
enum PuzzleQaKind: string
{
    case Question = 'question';
    case Answer = 'answer';
    case Tip = 'tip';

    /**
     * The longest text the kind takes (D-limits): a question 500, an answer 1,000, a tip 280 characters
     */
    public function maxLength(): int
    {
        return match ($this) {
            self::Question => 500,
            self::Answer => 1000,
            self::Tip => 280,
        };
    }
}
