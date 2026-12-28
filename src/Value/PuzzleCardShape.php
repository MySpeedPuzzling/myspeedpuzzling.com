<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where the viewer's box stands on the puzzle's card and how high it is (docs/features/puzzle-card.md "What a list says"). A list
 * that opens the card says it beforehand, so nothing moves when the card arrives: expected() from what the list knows, of()
 * from the card itself - PuzzleCardShapeTest holds the two together.
 */
enum PuzzleCardShape: string
{
    /** Left out: it would only repeat that nobody has solved the puzzle */
    case None = 'none';
    /** Under the numbers, one line: it only says what is for members */
    case Under = 'under';
    case One = 'one';
    case Two = 'two';

    /**
     * @param null|PuzzleCardLines $lines null: no time of the viewer's on the puzzle, as far as the list knows
     * @param bool $nobodySolved nobody at all, the viewer neither - a list that does not know it says false
     * @param bool $hasEstimate the list shows the viewer an estimate for the puzzle
     */
    public static function expected(null|PuzzleCardLines $lines, bool $isMember, bool $predictionsOff, bool $nobodySolved, bool $hasEstimate): self
    {
        return match (true) {
            $lines !== null => $lines->areTwo($predictionsOff) ? self::Two : self::One,
            $nobodySolved && $hasEstimate === false => self::None,
            $isMember === false && $predictionsOff === false => self::Under,
            default => self::One,
        };
    }

    public static function of(null|PuzzleCardBox $box): self
    {
        return match (true) {
            $box === null => self::None,
            $box->lead === PuzzleCardBoxLead::ForMembers => self::Under,
            $box->hasTwoLines => self::Two,
            default => self::One,
        };
    }
}
