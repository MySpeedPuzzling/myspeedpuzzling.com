<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * The background upload an event photo was to be made of is not there (any more): never uploaded, expired, attached
 * already (the answer got lost and the attach came again), or another player's token (PhotoStash::restore()).
 */
final class EventPhotoUploadNotFound extends UnprocessableEntityHttpException
{
}
