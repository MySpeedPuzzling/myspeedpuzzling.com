<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Undo of a person who left a list (docs/features/undo.md "People"): they could not be added there today either. The page says
 * one sentence for every reason - which one it was may be somebody else's business (a block).
 */
final class CanNotBePutBack extends ConflictHttpException
{
}
