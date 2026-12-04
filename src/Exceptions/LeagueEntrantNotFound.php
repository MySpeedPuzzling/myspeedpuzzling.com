<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A league team that does not exist, or one of another league.
 */
final class LeagueEntrantNotFound extends NotFoundHttpException
{

}
