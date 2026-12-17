<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * No such collection, turned off, on an event this viewer can not see, or only for other people - always the same answer,
 * which of them it is stays a secret (docs/features/collections/event-collections.md)
 */
final class EventCollectionNotFound extends NotFoundHttpException
{
}
