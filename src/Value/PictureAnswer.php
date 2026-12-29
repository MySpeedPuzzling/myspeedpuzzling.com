<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A moderator's answer to a suggested picture (docs/features/puzzle-pictures.md, "The four answers"): on a card of the
 * picture review and on the request's own page. It is only a pair of what the record knows already - what happens to the
 * main picture (PuzzleImageChoice) and to the box picture (BoxPictureChange) - and the log keeps that pair, so whoever reads
 * the log for "was the suggested picture taken" (the image pipeline) finds the same words as before.
 */
enum PictureAnswer: string
{
    case NewMain = 'proposed';
    case NewMainOldIsBox = 'proposed_old_is_box';
    case NewIsBox = 'proposed_is_box';
    case Keep = 'keep';

    /**
     * The key on a computer and the place in the list - always the same, also when an answer is left out.
     */
    public function number(): int
    {
        return match ($this) {
            self::NewMain => 1,
            self::NewMainOldIsBox => 2,
            self::NewIsBox => 3,
            self::Keep => 4,
        };
    }

    public function image(): PuzzleImageChoice
    {
        return match ($this) {
            self::NewMain, self::NewMainOldIsBox => PuzzleImageChoice::Proposed,
            self::NewIsBox, self::Keep => PuzzleImageChoice::Keep,
        };
    }

    /**
     * @param null|string $shown The box picture the page showed (BoxPictureChange::$shown)
     */
    public function boxPicture(null|string $shown): null|BoxPictureChange
    {
        return match ($this) {
            self::NewMainOldIsBox => BoxPictureChange::fromMain($shown),
            self::NewIsBox => BoxPictureChange::fromProposal($shown),
            self::NewMain, self::Keep => null,
        };
    }
}
