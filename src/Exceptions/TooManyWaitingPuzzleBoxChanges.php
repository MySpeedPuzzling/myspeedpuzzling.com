<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * One person has MAX suggestions waiting for the box, like TooManyWaitingSuggestions for a puzzle. Ask
 * PuzzleBoxChangeRequests::hasRoomFor() before a window is offered, so nobody fills it in for nothing.
 */
final class TooManyWaitingPuzzleBoxChanges extends ConflictHttpException
{
    public const int MAX = 5;

    public function __construct()
    {
        parent::__construct(sprintf('%d suggestions of this player wait for review on this box already', self::MAX));
    }
}
