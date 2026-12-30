<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which of the puzzle's pictures a suggested one is meant to be (PuzzleChangeRequest::$proposedImagePlace,
 * docs/features/puzzle-pictures.md "What players do"). What becomes of it is the moderator's answer (PictureAnswer).
 */
enum ProposedPicturePlace: string
{
    case Main = 'main';
    case Box = 'box';

    /**
     * A row without one - every request from before the box pictures, and of a main picture - means the main picture.
     */
    public static function fromStored(null|string $place): self
    {
        return $place === self::Box->value ? self::Box : self::Main;
    }
}
