<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Exception;

/**
 * Turning an event's collection on needs both answers: who can add puzzles, and who can see it
 */
final class EventCollectionAnswersMissing extends Exception
{
}
