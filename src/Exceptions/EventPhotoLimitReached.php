<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * An event holds at most EventPhotoLimits::OFFICIAL_PER_EVENT official photos, and a player uploads at most EventPhotoLimits::COMMUNITY_PER_PLAYER_PER_EVENT community photos to one event.
 */
final class EventPhotoLimitReached extends UnprocessableEntityHttpException
{
}
