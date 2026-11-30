<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * The unfinished result's round has no time limit yet (or the event has no round for the puzzle and solo/pair/team) and
 * no limit was typed - or the typed one is not 1 to 600 minutes (docs/features/competitions-management/
 * unfinished-results-plan.md, "Typed time limit"). A subclass of UnfinishedResultNeedsTimeLimit, so every existing catch
 * keeps refusing it; the forms put it on the time limit field, the API on `time_limit_minutes`.
 */
final class UnfinishedResultNeedsTypedTimeLimit extends UnfinishedResultNeedsTimeLimit
{
    public const int MAX_MINUTES = 600;

    /**
     * A typed limit the save accepts - null for none or anything outside 1..600 minutes
     */
    public static function acceptable(null|int $typedMinutesLimit): null|int
    {
        return $typedMinutesLimit !== null && $typedMinutesLimit >= 1 && $typedMinutesLimit <= self::MAX_MINUTES
            ? $typedMinutesLimit
            : null;
    }
}
