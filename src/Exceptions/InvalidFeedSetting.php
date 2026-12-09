<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use DomainException;
use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;

/**
 * A Customize feed value that is not one of the choices - answered 422
 */
#[WithHttpStatus(422)]
final class InvalidFeedSetting extends DomainException
{
}
