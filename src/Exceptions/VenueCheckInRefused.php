<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\VenueCheckInRefusal;

final class VenueCheckInRefused extends \Exception
{
    public function __construct(
        public readonly VenueCheckInRefusal $refusal,
    ) {
        parent::__construct(sprintf('Online venue: %s', $refusal->value));
    }
}
