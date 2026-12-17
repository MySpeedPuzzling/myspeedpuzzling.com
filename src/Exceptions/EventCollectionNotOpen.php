<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Exception;

/**
 * The player sees the collection but can not add to it: the event is over, or adding is for other people (the attendees,
 * until they say "I'm going")
 */
final class EventCollectionNotOpen extends Exception
{
}
