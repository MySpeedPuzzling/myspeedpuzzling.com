<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compact, locale-aware day(s) of an event for labels and sentences: "Oct 10", "Oct 10–11", "Feb 6–7, 2027", "10–11 oct.",
 * "10. 10.", "10月10日–11日". The events pages' range (EventsPageDates: what two days share is written once), but the year
 * only shows when the event does not end this year, and English stays American as in the site's other dates.
 */
readonly final class EventDateFormatter
{
    public function __construct(
        private ClockInterface $clock,
        private TranslatorInterface $translator,
        private EventsPageDates $eventsPageDates,
    ) {
    }

    public function format(DateTimeImmutable $dateFrom, null|DateTimeImmutable $dateTo = null, null|string $locale = null): string
    {
        $locale ??= $this->translator->getLocale();
        $withYear = ($dateTo ?? $dateFrom)->format('Y') !== $this->clock->now()->format('Y');

        return $this->eventsPageDates->range(
            $dateFrom,
            $dateTo,
            $withYear ? 'yMMMd' : 'MMMd',
            $locale === 'en' ? 'en_US' : $locale,
        );
    }
}
