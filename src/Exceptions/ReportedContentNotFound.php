<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The reported thing does not exist (any more), or it is the reporter's own
 */
final class ReportedContentNotFound extends NotFoundHttpException
{
}
