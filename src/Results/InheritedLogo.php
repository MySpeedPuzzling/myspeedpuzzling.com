<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\EventLogo;
use SpeedPuzzling\Web\Value\EventLogoSource;

/**
 * What an event or a series would show without a logo of its own (EventLogo) - its series' or its organization's - and
 * whose it is, for the edit forms' "Uses the logo of Maple Puzzle Club" (EventLogoInheritance)
 */
readonly final class InheritedLogo
{
    public function __construct(
        public EventLogo $logo,
        // The series' or the organization's name
        public string $fromName,
    ) {
    }

    public function fromSeries(): bool
    {
        return $this->logo->source === EventLogoSource::Series;
    }
}
