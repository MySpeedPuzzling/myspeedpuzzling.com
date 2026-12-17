<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\SeriesEditions;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;

/**
 * A date of a series made by "Add the next dates" is named "<series> 4 February 2027" (AddEditionsFormData::nameFor()).
 * When such a date moves, its name is offered with the new day - only a name that ends with exactly the day we wrote.
 */
readonly final class DayInName
{
    private const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];
    // As EditionsPreview and the wizard's Dates step write it
    private const string SKELETON = 'yMMMMd';

    public function __construct(
        private EventsPageDates $eventsPageDates,
    ) {
    }

    /**
     * The language the name's end is written in, null when the name does not end with that day
     */
    public function localeOf(string $name, DateTimeImmutable $day): null|string
    {
        foreach (self::LOCALES as $locale) {
            $written = $this->eventsPageDates->format($day, self::SKELETON, $locale);

            if (str_ends_with($name, $written) === false) {
                continue;
            }

            $before = $this->before($name, $written);

            // "14 February 2027" does not end with "4 February 2027"
            if (trim($before) !== '' && preg_match('/\d\z/', $before) === 0) {
                return $locale;
            }
        }

        return null;
    }

    /**
     * The name without its day - what the form's script puts the new one behind
     */
    public function base(string $name, DateTimeImmutable $day, string $locale): string
    {
        return $this->before($name, $this->eventsPageDates->format($day, self::SKELETON, $locale));
    }

    public function moved(string $name, DateTimeImmutable $from, DateTimeImmutable $to): string
    {
        $locale = $this->localeOf($name, $from);

        return $locale === null ? $name : $this->base($name, $from, $locale) . $this->eventsPageDates->format($to, self::SKELETON, $locale);
    }

    private function before(string $name, string $written): string
    {
        return substr($name, 0, strlen($name) - strlen($written));
    }
}
