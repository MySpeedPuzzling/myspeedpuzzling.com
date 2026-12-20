<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * No such time-lapse video - or not one this viewer may watch (venue.md §5: the same 404 either way, so a link tells
 * nothing about a video that is not shown)
 */
final class OnlineTimelapseVideoNotFound extends NotFoundHttpException
{
}
