<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\GuestRegistrationRefusal;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A step of a registration without an account that is not possible - thrown before anything changed.
 */
final class GuestRegistrationRefused extends ConflictHttpException
{
    public function __construct(
        public readonly GuestRegistrationRefusal $refusal,
    ) {
        parent::__construct(sprintf('Guest registration refused (%s)', $refusal->value));
    }
}
