<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;

/**
 * A change of a registration by rounds that is not possible (RoundRegistrations) - thrown before anything changed.
 */
final class RoundRegistrationRefused extends \Exception
{
    public function __construct(
        public readonly RoundRegistrationRefusal $refusal,
    ) {
        parent::__construct(sprintf('Round registration refused (%s)', $refusal->value));
    }
}
