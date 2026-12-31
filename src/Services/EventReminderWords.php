<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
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
        $startsAt = $facts?->saysTheTime() === true ? $facts->startsAt : null;
        $event = $notification->participantLinkCompetitionName ?? '';

        if ($notification->notificationType !== NotificationType::EventTomorrow) {
            return $this->ofRound($event, $notification->roundName ?? '', $notification->roundGeneratedName, $startsAt, $facts->timezone ?? 'UTC', $facts?->table);
        }

        $sentence = $facts?->day === null
            ? $event
            : $this->translator->trans('round_registration.reminder.event', [
                '%event%' => $event,
                '%when%' => $this->date($facts->day, $facts->timezone, $startsAt === null ? 'EEEEdMMMM' : 'EEEEdMMMMHmm'),
            ]);

        return $this->withTable($sentence, $facts?->table);
    }

    /**
     * @param null|DateTimeImmutable $startsAt null = it is said without a clock
     */
    public function ofRound(string $event, string $roundName, null|GeneratedRoundName $generatedName, null|DateTimeImmutable $startsAt, string $timezone, null|string $table): string
    {
        return $this->withTable($this->translator->trans('round_registration.reminder.' . ($startsAt === null ? 'round_soon' : 'round'), [
            '%event%' => $event,
            '%round%' => $this->roundNames->shown($roundName, $generatedName),
            '%time%' => $startsAt !== null ? $this->date($startsAt, $timezone, 'Hmm') : '',
        ]), $table);
    }

    private function withTable(string $sentence, null|string $table): string
    {
        return $table === null
            ? $sentence
            : $sentence . $this->sentenceEnd() . $this->translator->trans('round_registration.reminder.table', ['%table%' => $table]);
    }

    private function date(DateTimeImmutable $moment, string $timezone, string $skeleton): string
    {
        $locale = $this->dateLocale->shown($this->localeSwitcher->getLocale());
        $pattern = new IntlDatePatternGenerator($locale)->getBestPattern($skeleton);
        $formatted = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $timezone, pattern: is_string($pattern) ? $pattern : null)->format($moment);

        return is_string($formatted) ? $formatted : $moment->format('H:i');
    }

    private function sentenceEnd(): string
    {
        return $this->localeSwitcher->getLocale() === 'ja' ? '。' : '. ';
    }
}
