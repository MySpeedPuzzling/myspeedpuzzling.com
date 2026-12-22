<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A moderator answered already whether these puzzles come in one box - the name of the box, null = separate boxes.
 */
final class PuzzleBoxAlreadyKnown extends ConflictHttpException
{
    public function __construct(
        readonly public null|string $boxName,
    ) {
        parent::__construct($boxName !== null
            ? sprintf('These puzzles are in one box already: "%s".', $boxName)
            : 'A moderator checked these puzzles: each comes in a box of its own.');
    }
}
