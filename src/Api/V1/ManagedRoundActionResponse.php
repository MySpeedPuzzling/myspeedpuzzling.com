<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * The answer of a competition management action: what happened and the round as it is right after it (read again from
 * the database, never from the request).
 */
final class ManagedRoundActionResponse
{
    public const string REVEALED = 'revealed';
    public const string ALREADY_REVEALED = 'already_revealed';
    public const string STARTED = 'started';
    public const string ALREADY_RUNNING = 'already_running';
    public const string SCHEDULED = 'scheduled';
    public const string CANCELLED = 'cancelled';
    public const string STOPPED = 'stopped';
    public const string RESET = 'reset';
    // The stopwatch is exactly as it was (e.g. a stop of a stopwatch that never ran)
    public const string UNCHANGED = 'unchanged';

    public function __construct(
        public string $outcome,
        public ManagedRoundResponse $round,
    ) {
    }
}
