<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A time-lapse chunk that is not taken (docs/features/online-competitions/venue.md §5, RegisterOnlineMediaHandler):
 * `timelapse_off` - the person's switch is off, or the round films nothing (simple timer); `timelapse_closed` - not of
 * the round clock's current run (a Reset started another one, or the round was never started), taken outside the run, or
 * sent after the cutoff (RegisterOnlineMediaHandler::TIMELAPSE_AFTER_END_SECONDS after the round's end). The phone's
 * outbox drops the chunk as refused. An HTTP exception, so UnwrapHttpExceptionMiddleware hands it to the controller as
 * itself.
 */
final class OnlineTimelapseRefused extends ConflictHttpException
{
    public const string OFF = 'timelapse_off';
    public const string CLOSED = 'timelapse_closed';

    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct($reason);
    }
}
