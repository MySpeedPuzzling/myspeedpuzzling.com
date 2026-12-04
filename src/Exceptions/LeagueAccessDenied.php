<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The acting player may not do this: put a league under a home they cannot edit, or add a round of an event they cannot edit.
 */
final class LeagueAccessDenied extends AccessDeniedHttpException
{

}
