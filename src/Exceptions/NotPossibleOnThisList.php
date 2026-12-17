<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * The type of the collection does not allow it (Value\CollectionType): copies, photos of a copy, lending and labels are
 * for puzzles the player has, "done" for lists that keep a Done section, arriving for ordered puzzles. The pages never
 * offer it - this is a page left open while the type changed, or a made-up request.
 */
final class NotPossibleOnThisList extends UnprocessableEntityHttpException
{
}
