<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;

/**
 * The address was confirmed once, or nothing says it is wrong: changing it takes the password (ChangeAccountEmail)
 */
#[WithHttpStatus(Response::HTTP_CONFLICT)]
final class EmailNeedsNoCorrection extends \Exception
{
}
