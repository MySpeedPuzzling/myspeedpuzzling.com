<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Gone, or not this player's to see or remove
 */
final class EventCollectionEntryNotFound extends NotFoundHttpException
{
}
