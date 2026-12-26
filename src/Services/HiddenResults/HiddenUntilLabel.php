<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HiddenResults;

use DateTimeImmutable;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use SpeedPuzzling\Web\Services\DateLocale;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * "Sat 14 Dec, 10:00" - a hidden result's moment in the page's language, in the zone it was chosen in (a round: the
 * round's own zone). Twig: hidden_until_moment().
 */
readonly final class HiddenUntilLabel
{
    public function __construct(
        private LocaleSwitcher $localeSwitcher,
        private DateLocale $dateLocale,
    ) {
    }

    public function format(DateTimeImmutable $moment, null|string $timezone): string
    {
        $zone = TimezoneIdentifier::normalize($timezone) ?? 'UTC';
        $locale = $this->dateLocale->shown($this->localeSwitcher->getLocale());
        $pattern = IntlDatePatternGenerator::create($locale)?->getBestPattern('EEEdMMMHHmm');

        $formatter = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $zone, null, $pattern !== false && $pattern !== null ? $pattern : 'EEE d MMM, HH:mm');
        $formatted = $formatter->format($moment);

        return $formatted !== false ? $formatted : $moment->setTimezone(new \DateTimeZone($zone))->format('D j M, H:i');
    }
}
