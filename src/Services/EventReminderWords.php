<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use SpeedPuzzling\Web\Results\EventReminderFacts;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Puzzle Cup: Round 1 starts at 10:00. Your table: A 14" - the same words in the bell and on the phone
 * (docs/features/event-reminders.md). The clock is the one of the event; an online event is told without one.
 */
readonly final class EventReminderWords
{
    public function __construct(
        private TranslatorInterface $translator,
        private LocaleSwitcher $localeSwitcher,
        private DateLocale $dateLocale,
        private RoundNames $roundNames,
    ) {
    }

    public function of(PlayerNotification $notification): string
    {
        $facts = $notification->reminder;
        $time = $facts?->saysTheTime() === true && $facts->startsAt !== null ? $this->date($facts->startsAt, $facts, 'Hmm') : null;
        $parameters = ['%event%' => $notification->participantLinkCompetitionName ?? ''];

        if ($notification->notificationType === NotificationType::EventTomorrow) {
            $sentence = $facts?->day === null
                ? $parameters['%event%']
                : $this->translator->trans('round_registration.reminder.event', [
                    ...$parameters,
                    '%when%' => $this->date($facts->day, $facts, $time === null ? 'EEEEdMMMM' : 'EEEEdMMMMHmm'),
                ]);
        } else {
            $sentence = $this->translator->trans('round_registration.reminder.' . ($time === null ? 'round_soon' : 'round'), [
                ...$parameters,
                '%round%' => $this->roundNames->shown($notification->roundName ?? '', $notification->roundGeneratedName),
                '%time%' => $time ?? '',
            ]);
        }

        if ($facts?->table === null) {
            return $sentence;
        }

        return $sentence . $this->sentenceEnd() . $this->translator->trans('round_registration.reminder.table', ['%table%' => $facts->table]);
    }

    private function date(DateTimeImmutable $moment, EventReminderFacts $facts, string $skeleton): string
    {
        $locale = $this->dateLocale->shown($this->localeSwitcher->getLocale());
        $pattern = new IntlDatePatternGenerator($locale)->getBestPattern($skeleton);
        $formatted = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $facts->timezone, pattern: is_string($pattern) ? $pattern : null)->format($moment);

        return is_string($formatted) ? $formatted : $moment->format('H:i');
    }

    private function sentenceEnd(): string
    {
        return $this->localeSwitcher->getLocale() === 'ja' ? '。' : '. ';
    }
}
