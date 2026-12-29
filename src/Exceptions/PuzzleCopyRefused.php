<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * "Copy these puzzles to other nights" refused - no night was changed
 */
final class PuzzleCopyRefused extends ConflictHttpException
{
    // A night (or the one copied from) is not what the page showed any more: other puzzles, started, a result
    public const string CHANGED = 'changed';
    // A puzzle of the night copied from is still secret
    public const string SECRET_HERE = 'secret_here';
    // A puzzle that would go from a ticked night is still secret there
    public const string SECRET_THERE = 'secret_there';

    public function __construct(
        readonly public string $reason,
        // The still secret puzzle, and the night it is on
        readonly public null|string $puzzleName = null,
        readonly public null|string $roundId = null,
    ) {
        parent::__construct(sprintf('The puzzles were not copied (%s). Nothing was changed.', $reason));
    }
}
