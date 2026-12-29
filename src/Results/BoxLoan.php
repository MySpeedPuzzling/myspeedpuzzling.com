<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A box as it could be lent or borrowed now: which of its puzzles go, and which stay out and why
 * (Services\WholeBoxLending).
 */
readonly final class BoxLoan
{
    // The puzzle is lent out already: a loan would take it from whoever has it
    public const string LENT = 'lent';
    // The player has it from somebody: not theirs to lend, or nothing new to borrow
    public const string BORROWED = 'borrowed';
    public const string NOT_OWNED = 'not_owned';
    // Something of the person it is borrowed from: what, is theirs to tell
    public const string UNAVAILABLE = 'unavailable';

    // More are counted: an advent calendar has 24
    private const int NAMES_UP_TO = 5;

    /**
     * @param list<string> $puzzleIds
     * @param array<self::*, list<string>> $leftOut reason => the names of the puzzles
     */
    public function __construct(
        public PuzzleBoxView $box,
        public array $puzzleIds,
        public array $leftOut,
    ) {
    }

    /**
     * @return array<self::*, string> reason => "Lighthouse, Harbour"
     */
    public function namesLeftOut(): array
    {
        return array_map(static function (array $names): string {
            $more = count($names) - self::NAMES_UP_TO;
            $shown = implode(', ', array_slice($names, 0, self::NAMES_UP_TO));

            return $more > 0 ? $shown . ' +' . $more : $shown;
        }, $this->leftOut);
    }

    public function isPossible(): bool
    {
        return $this->puzzleIds !== [];
    }
}
