<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Exception;

/**
 * At most EventCollectionEntry::MAX_PER_PERSON puzzles of one person in one event's collection
 */
final class EventCollectionEntriesLimitReached extends Exception
{
}
