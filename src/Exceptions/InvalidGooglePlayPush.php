<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A request to the Google Play notification endpoint that is not Google's Pub/Sub push for our app - routine (info).
 */
final class InvalidGooglePlayPush extends \RuntimeException
{
}
