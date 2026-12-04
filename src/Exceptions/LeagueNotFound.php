<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A league that does not exist (or an id that is no UUID).
 */
final class LeagueNotFound extends NotFoundHttpException
{

}
