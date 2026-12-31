<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Results\AnswerReminderEmail;
use SpeedPuzzling\Web\Results\PersonWithMissingAnswers;
use SpeedPuzzling\Web\Results\RegistrationQuestionAsked;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the e-mail about missing answers says - one place for the e-mail and for what the organisers see of it before they send it
 */
readonly final class AnswerReminderEmails
{
    public function __construct(
        private TranslatorInterface $translator,
        private RegistrationQuestionLabels $labels,
        private EventsPageDates $dates,
    ) {
    }

    public function of(PersonWithMissingAnswers $person, Competition $competition, string $locale): AnswerReminderEmail
    {
        $firstDay = $competition->dateFrom ?? $competition->dateTo;
        $lastDay = $this->lastDay($competition, $locale);
        $count = ['%count%' => count($person->questions)];
        // An event without a date asks nothing
        assert($firstDay !== null);

        return new AnswerReminderEmail(
            subject: $this->text('subject', $locale, ['%event%' => $competition->name, ...$count]),
            title: $this->text('title', $locale, $count),
            introHtml: $this->text('intro', $locale, [
                '%event%' => self::escape($competition->name),
                '%date%' => self::day($this->dates->range($firstDay, $competition->dateTo, 'yMMMMd', $locale)),
            ]),
            questions: array_map(fn (RegistrationQuestionAsked $asked): string => $this->labels->of($asked, $locale), $person->questions),
            untilHtml: implode(' ', array_filter([
                $lastDay !== null ? $this->text('until', $locale, ['%date%' => self::day($lastDay)]) : null,
                $person->mayStillSayNotKnownYet ? $this->text('not_known_yet', $locale) : null,
            ])),
            button: $this->text('button', $locale, $count),
            reply: $this->text('reply', $locale),
        );
    }

    /** Null = until the event begins */
    public function lastDay(Competition $competition, string $locale): null|string
    {
        $lastDay = $competition->registrationQuestions()->lastDayForChanges($competition->dateFrom, $competition->dateTo);

        return $lastDay !== null ? $this->dates->format($lastDay, 'yMMMMd', $locale) : null;
    }

    /** @param array<string, string|int> $parameters */
    private function text(string $key, string $locale, array $parameters = []): string
    {
        return $this->translator->trans('answer_reminder.' . $key, $parameters, 'emails', $locale);
    }

    /** Never broken between the day's number and the month */
    private static function day(string $day): string
    {
        return self::escape((string) preg_replace('/(?<=\d|\d\.) (?=\p{L})/u', "\u{a0}", $day));
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
