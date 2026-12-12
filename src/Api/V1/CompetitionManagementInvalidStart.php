<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A 422 of the stopwatch operations (docs/features/api/README.md "Competition management"): the start asked for is
 * not a valid moment (RoundStopwatchRefusal::InvalidStart) - the client's mistake, explained to it, nothing changed.
 */
final class CompetitionManagementInvalidStart extends UnprocessableEntityHttpException
{
}
