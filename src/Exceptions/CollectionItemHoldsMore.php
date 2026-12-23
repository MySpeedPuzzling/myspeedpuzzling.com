<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The item holds something that would be lost with it (BareCollectionItem) - it never leaves a collection at one tap. An HTTP
 * exception, so UnwrapHttpExceptionMiddleware hands it to the controller as itself.
 */
final class CollectionItemHoldsMore extends ConflictHttpException
{
}
