<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Exception;

/**
 * At most EventCollectionPerson::MAX_PER_COLLECTION chosen people
 */
final class EventCollectionPeopleLimitReached extends Exception
{
}
