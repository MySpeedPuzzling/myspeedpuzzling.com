<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Undo of a return (docs/features/undo.md) when the organization has lent the puzzle to somebody since: there is one open loan per
 * organization and puzzle, and the new one stays. The page says who has it, to whoever may know.
 */
final class PuzzleLentAgain extends ConflictHttpException
{
}
