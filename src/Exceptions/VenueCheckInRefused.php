<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\VenueCheckInRefusal;

final class VenueCheckInRefused extends \Exception
{
    public function __construct(
        public readonly VenueCheckInRefusal $refusal,
        // Where it stands in the form, for a partner: the round and which of the names
        public readonly null|string $roundId = null,
        public readonly null|int $partner = null,
    ) {
        parent::__construct(sprintf('Online venue: %s', $refusal->value));
    }
}
