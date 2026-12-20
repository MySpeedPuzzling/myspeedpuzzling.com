<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Week of 18 Jan 2027" - how every page writes the day of a round whose day is not known yet (RoundDay): the first day
 * of its week in the round's zone, never as if the night were on it. Twig: week_of(moment, timezone, skeleton, inline).
 */
readonly final class RoundWeekOf
{
    public function __construct(
        private EventsPageDates $dates,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * $inline = inside a sentence ("Next week of 18 Jan")
     */
    public function format(DateTimeImmutable $startsAt, string $timezone, string $skeleton = 'yMMMd', bool $inline = false): string
    {
        return $this->translator->trans($inline ? 'competition.round.week_of_inline' : 'competition.round.week_of', [
            '%date%' => $this->firstDay($startsAt, $timezone, $skeleton),
        ]);
    }

    /**
     * The first day of the week alone, for a sentence of its own ("… in the week of %date%")
     */
    public function firstDay(DateTimeImmutable $startsAt, string $timezone, string $skeleton = 'yMMMd'): string
    {
        return $this->dates->format($startsAt->setTimezone(new DateTimeZone($timezone)), $skeleton);
    }
}
