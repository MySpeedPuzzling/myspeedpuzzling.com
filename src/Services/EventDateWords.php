<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Days and times by the clock of an event, in the language of whoever reads the line (EventReminderWords, EventChangeWords)
 */
readonly final class EventDateWords
{
    public const string TIME = 'Hmm';
    public const string DAY = 'EEEEdMMMM';
    public const string DAY_AND_TIME = 'EEEEdMMMMHmm';

    public function __construct(
        private LocaleSwitcher $localeSwitcher,
        private DateLocale $dateLocale,
    ) {
    }

    public function of(DateTimeImmutable $moment, string $timezone, string $skeleton): string
    {
        $locale = $this->dateLocale->shown($this->localeSwitcher->getLocale());
        $pattern = new IntlDatePatternGenerator($locale)->getBestPattern($skeleton);
        $formatted = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $timezone, pattern: is_string($pattern) ? $pattern : null)->format($moment);

        return is_string($formatted) ? $formatted : $moment->format('H:i');
    }

    /**
     * Between two sentences of one line
     */
    public function sentenceEnd(): string
    {
        return $this->localeSwitcher->getLocale() === 'ja' ? '。' : '. ';
    }
}
