<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\EventOfPersonNow;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Results\RoundOfPersonNow;
use SpeedPuzzling\Web\Value\EventChange;
use SpeedPuzzling\Web\Value\EventChangeKind;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Puzzle Cup: Round 1 now starts at 10:30. New place: Sports hall" - the same words in the bell and on the phone
 * (docs/features/event-changed.md). Stored is only that something changed: what it is now is read when the line is shown, so a
 * line nobody opened yet never says a time that is not true any more.
 */
readonly final class EventChangeWords
{
    /** What still fits a lock screen beside the event's name; "more" leads to the page */
    private const int SENTENCES = 3;

    public function __construct(
        private TranslatorInterface $translator,
        private EventDateWords $eventDateWords,
        private RoundNames $roundNames,
    ) {
    }

    public function of(PlayerNotification $notification): string
    {
        $event = $notification->eventNow;
        $sentences = $event === null ? [] : $this->sentences($event);

        if ($sentences === []) {
            // The round is gone, or no longer theirs
            $sentences = [$this->trans('something')];
        } elseif (count($sentences) > self::SENTENCES) {
            $sentences = [...array_slice($sentences, 0, self::SENTENCES - 1), $this->trans('more')];
        }

        return $this->trans('event', [
            '%event%' => $notification->participantLinkCompetitionName ?? '',
            '%what%' => implode($this->eventDateWords->sentenceEnd(), $sentences),
        ]);
    }

    /**
     * @return list<string> what matters most first
     */
    private function sentences(EventOfPersonNow $event): array
    {
        $starts = [];
        $tables = [];

        foreach ($event->rounds as $round) {
            foreach ($event->changes as $change) {
                if ($change->roundId === $round->id) {
                    $change->kind === EventChangeKind::Table
                        ? $tables[] = $this->table($round, isTheirOnlyRound: count($event->rounds) === 1)
                        : $starts[] = $this->start($round, $change, $event);
                }
            }
        }

        $sentences = [
            $this->isAbout(EventChangeKind::Day, $event) && $event->now->day !== null
                ? $this->trans('day', ['%day%' => $this->eventDateWords->of(new DateTimeImmutable($event->now->day . ' 12:00', $event->zone), $event->zone->getName(), EventDateWords::DAY)])
                : null,
            ...$starts,
            $this->isAbout(EventChangeKind::Place, $event) && $event->now->place !== null ? $this->trans('place', ['%place%' => $event->now->place]) : null,
            ...$tables,
        ];

        return array_values(array_filter($sentences, static fn (null|string $sentence): bool => $sentence !== null));
    }

    private function start(RoundOfPersonNow $round, EventChange $change, EventOfPersonNow $event): null|string
    {
        $name = ['%round%' => $this->roundNames->shown($round->name, $round->generatedName)];

        // Its people sit in many time zones: the event's clock would mislead them (EventReminderFacts::saysTheTime())
        if ($event->now->isOnline) {
            return $this->trans('round_online', $name);
        }

        if ($round->now->day === null) {
            return null;
        }

        $at = $round->now->startsAt($event->zone);
        $when = fn (string $skeleton): string => $at === null ? '' : $this->eventDateWords->of($at, $event->zone->getName(), $skeleton);

        return match (true) {
            $round->now->time === null => $this->trans('round_day', [...$name, '%day%' => $when(EventDateWords::DAY)]),
            $change->onAnotherDay => $this->trans('round_day_and_time', [...$name, '%when%' => $when(EventDateWords::DAY_AND_TIME)]),
            default => $this->trans('round_time', [...$name, '%time%' => $when(EventDateWords::TIME)]),
        };
    }

    private function table(RoundOfPersonNow $round, bool $isTheirOnlyRound): null|string
    {
        if ($round->now->table === null) {
            return null;
        }

        return $isTheirOnlyRound
            ? $this->trans('table', ['%table%' => $round->now->table])
            : $this->trans('table_in_round', ['%table%' => $round->now->table, '%round%' => $this->roundNames->shown($round->name, $round->generatedName)]);
    }

    private function isAbout(EventChangeKind $kind, EventOfPersonNow $event): bool
    {
        return array_any($event->changes, static fn (EventChange $change): bool => $change->kind === $kind);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans('round_registration.changed.' . $key, $parameters);
    }
}
