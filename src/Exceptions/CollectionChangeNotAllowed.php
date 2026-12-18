<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The player sees this shared collection, but may not add to it (or not take this puzzle off): their level never allowed
 * it, or it changed while the page was open.
 */
final class CollectionChangeNotAllowed extends AccessDeniedHttpException
{
    public function __construct()
    {
        parent::__construct('You cannot change this collection.');
    }
}
