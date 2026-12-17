<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\VenueAnswerRefusal;

final class VenueAnswerRefused extends \Exception
{
    public function __construct(
        public readonly VenueAnswerRefusal $refusal,
    ) {
        parent::__construct(sprintf('Online venue: %s', $refusal->value));
    }
}
