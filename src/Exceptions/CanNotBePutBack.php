<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Undo (docs/features/undo.md) of something that could not be made today either, or that changed since. The page says
 * one sentence for every reason - which one it was may be somebody else's business (a block).
 */
final class CanNotBePutBack extends ConflictHttpException
{
}
