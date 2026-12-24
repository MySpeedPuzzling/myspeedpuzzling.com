<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The event has no online round, so no Stage to watch (OnlineStageWatchGate)
 */
final class StageWatchDayNotFound extends NotFoundHttpException
{
}
