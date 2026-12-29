<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;

/**
 * A new account confirms its address before the free trial (docs/features/free-trial/README.md D9). Never thrown for an
 * account from before the rule.
 */
#[WithHttpStatus(Response::HTTP_CONFLICT)]
final class FreeTrialNeedsConfirmedEmail extends \Exception
{
}
