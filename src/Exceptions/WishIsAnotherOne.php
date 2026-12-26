<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The puzzle was taken off the wishlist and wished for again since: the Undo of the first add has nothing to take back. An HTTP
 * exception, so UnwrapHttpExceptionMiddleware hands it to the controller as itself.
 */
final class WishIsAnotherOne extends ConflictHttpException
{
}
