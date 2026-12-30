<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What one "Send answers" did (AnswerBorrowRequestHandler): how many puzzles got this answer, and how many had one
 * already - somebody else on the club's team was faster - or were taken back by the asker meanwhile.
 */
final readonly class BorrowAnswerOutcome
{
    public function __construct(
        public int $saved,
        public int $tooLate,
    ) {
    }
}
