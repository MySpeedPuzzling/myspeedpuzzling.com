<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\PlayerNotification;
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
        $time = $facts?->saysTheTime() === true && $facts->startsAt !== null ? $this->eventDateWords->of($facts->startsAt, $facts->timezone, EventDateWords::TIME) : null;
        $parameters = ['%event%' => $notification->participantLinkCompetitionName ?? ''];

        if ($notification->notificationType === NotificationType::EventTomorrow) {
            $sentence = $facts?->day === null
                ? $parameters['%event%']
                : $this->translator->trans('round_registration.reminder.event', [
                    ...$parameters,
                    '%when%' => $this->eventDateWords->of($facts->day, $facts->timezone, $time === null ? EventDateWords::DAY : EventDateWords::DAY_AND_TIME),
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

        return $sentence . $this->eventDateWords->sentenceEnd() . $this->translator->trans('round_registration.reminder.table', ['%table%' => $facts->table]);
    }
}
