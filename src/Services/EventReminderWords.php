<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Puzzle Cup: Round 1 starts at 10:00. Your table: A 14" - the same words in the bell and on the phone
 * (docs/features/event-reminders.md). The clock is the one of the event; an online event is told without one.
 */
readonly final class EventReminderWords
{
    public function __construct(
        private TranslatorInterface $translator,
        private EventDateWords $eventDateWords,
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
                '%when%' => $this->eventDateWords->of($facts->day, $facts->timezone, $startsAt === null ? EventDateWords::DAY : EventDateWords::DAY_AND_TIME),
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
            '%time%' => $startsAt !== null ? $this->eventDateWords->of($startsAt, $timezone, EventDateWords::TIME) : '',
        ]), $table);
    }

    private function withTable(string $sentence, null|string $table): string
    {
        return $table === null
            ? $sentence
            : $sentence . $this->eventDateWords->sentenceEnd() . $this->translator->trans('round_registration.reminder.table', ['%table%' => $table]);
    }
}
