<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Taking the puzzle off would destroy something of the owner that the player cannot see. Never says what.
 */
final class OnlyOwnerRemovesPuzzle extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('Only the owner of the collection can remove this puzzle.');
    }
}
