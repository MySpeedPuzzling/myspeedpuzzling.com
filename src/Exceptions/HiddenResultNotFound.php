<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A hidden result that does not exist - or is somebody else's to manage: the two are never told apart.
 */
final class HiddenResultNotFound extends NotFoundHttpException
{
}
