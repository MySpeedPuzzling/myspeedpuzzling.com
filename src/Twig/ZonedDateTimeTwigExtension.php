<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\OrganizerMoment;
use SpeedPuzzling\Web\Services\ZonedDateTimeFormatter;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `zoned_datetime(moment, timezone, assumed = false)` and `timezone_name(timezone, assumed = false)` - see
 * ZonedDateTimeFormatter (`assumed`: the read model's `timezoneAssumed`, RoundTimezone::isAssumed()).
 * `organizer_moment(moment, timezone, assumed = false, timeKnown = true)` - the same moment on an organiser page
 * (OrganizerMoment).
 */
final class ZonedDateTimeTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly ZonedDateTimeFormatter $formatter,
        private readonly OrganizerMoment $organizerMoment,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('zoned_datetime', $this->formatter->format(...)),
            new TwigFunction('organizer_moment', $this->organizerMoment->format(...)),
            new TwigFunction('timezone_name', $this->formatter->timezoneName(...)),
        ];
    }
}
