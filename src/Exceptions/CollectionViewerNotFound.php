<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A player chosen to see a collection ("Only people I choose") that is not on the collection's list.
 */
final class CollectionViewerNotFound extends NotFoundHttpException
{
}
