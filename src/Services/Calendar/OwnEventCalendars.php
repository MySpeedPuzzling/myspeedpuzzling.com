<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetOwnEventToPlan;
use SpeedPuzzling\Web\Results\CalendarEntry;
use SpeedPuzzling\Web\Results\EventAttendance;
use SpeedPuzzling\Web\Results\OwnEventCalendar;
use SpeedPuzzling\Web\Results\OwnEventToPlan;
use SpeedPuzzling\Web\Results\OwnRoundToPlan;
use SpeedPuzzling\Web\Services\EventsPage\EventRowFactory;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Value\ClientDevice;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What stands in the calendar of somebody going to an event (docs/features/event-calendar.md): each of their rounds that is not
 * over, or the whole event while they are in none.
 *
 * The names of the rounds stay as the organiser wrote them (docs/design-system/decisions/icons-colours-words.md `rnme`).
 */
readonly final class OwnEventCalendars
{
    public function __construct(
        private GetOwnEventToPlan $getOwnEventToPlan,
        private UrlGeneratorInterface $urlGenerator,
        private EventsPageDates $dates,
        private TranslatorInterface $translator,
        private LocaleSwitcher $localeSwitcher,
        private RequestStack $requestStack,
        private ClockInterface $clock,
    ) {
    }

    /**
     * For a page that knows who is looking and at what: nothing is asked for a guest, somebody not going, an online event or
     * one that is over
     */
    public function onPage(string $competitionId, null|string $playerId, EventAttendance $attendance, bool $isPublic, bool $isOnline, bool $isPast): null|OwnEventCalendar
    {
        if ($playerId === null || $attendance->isGoing === false || $isPublic === false || $isOnline || $isPast) {
            return null;
        }

        return $this->of($competitionId, $playerId);
    }

    public function of(string $competitionId, string $playerId): null|OwnEventCalendar
    {
        $event = $this->getOwnEventToPlan->of($competitionId, $playerId);

        if ($event === null) {
            return null;
        }

        $now = $this->clock->now();
        // With its series: the name of an edition alone often says nothing
        $name = $event->reference->displayName();
        $rounds = array_values(array_filter($event->rounds, static fn (OwnRoundToPlan $round): bool => $round->isDayKnown));
        $url = $this->urlGenerator->generate($event->reference->routeName() ?? 'events', $event->reference->routeParameters(), UrlGeneratorInterface::ABSOLUTE_URL);
        $place = EventRowFactory::place(false, $event->location, $event->country, $this->localeSwitcher->getLocale());
        // Not $place->city: a location that names the country is the more exact one
        $where = $place->city === null && trim((string) $event->location) !== ''
            ? trim((string) $event->location)
            : implode(', ', array_filter([$place->city, $place->country]));
        $entries = [];

        foreach ($rounds as $round) {
            $entry = $this->round($round, $playerId, $name, $where, $url);

            if (self::isOver($entry, $now) === false) {
                $entries[] = $entry;
            }
        }

        if ($rounds === [] && $event->firstDay !== null && $event->lastDay !== null) {
            $entry = $this->wholeEvent($event, $event->firstDay, $event->lastDay, $competitionId, $playerId, $name, $where, $url);

            if (self::isOver($entry, $now) === false) {
                $entries[] = $entry;
            }
        }

        if ($entries === []) {
            return null;
        }

        $request = $this->requestStack->getCurrentRequest();

        return new OwnEventCalendar(
            competitionId: $competitionId,
            eventName: $name,
            entries: $entries,
            isOneTap: $request !== null && in_array(ClientDevice::fromRequest($request), [ClientDevice::IosApp, ClientDevice::WebIos], true),
        );
    }

    private function round(OwnRoundToPlan $round, string $playerId, string $eventName, string $where, string $url): CalendarEntry
    {
        $day = self::dayOf($round->startsAt, $round->timezone);
        $when = $round->isTimeKnown
            ? $this->dates->format($day, 'MMMEd') . ', ' . $this->translator->trans('event_detail.time.in_zone', [
                '%time%' => $this->dates->time($round->startsAt, $round->timezone),
                '%zone%' => $this->dates->zoneName($round->timezone),
            ])
            : null;

        return new CalendarEntry(
            uid: self::uid($round->id, $playerId),
            title: $eventName . ': ' . $round->name,
            roundName: $round->name,
            roundGeneratedName: $round->generatedName,
            startsAt: $round->isTimeKnown ? $round->startsAt : null,
            endsAt: $round->isTimeKnown && $round->minutesLimit > 0 ? $round->startsAt->modify('+' . $round->minutesLimit . ' minutes') : null,
            when: $when,
            firstDay: $day,
            lastDay: $day,
            timezone: $round->timezone,
            place: $where !== '' ? $where : null,
            lines: [
                $when ?? $this->translator->trans('event_calendar.time_not_known'),
                ...($round->table !== null ? [$this->translator->trans('round_registration.reminder.table', ['%table%' => $round->table])] : []),
                $this->translator->trans('event_calendar.look_again', ['%url%' => $url]),
            ],
            url: $url,
        );
    }

    private function wholeEvent(OwnEventToPlan $event, DateTimeImmutable $firstDay, DateTimeImmutable $lastDay, string $competitionId, string $playerId, string $name, string $where, string $url): CalendarEntry
    {
        return new CalendarEntry(
            uid: self::uid($competitionId, $playerId),
            title: $name,
            roundName: null,
            roundGeneratedName: null,
            startsAt: null,
            endsAt: null,
            when: null,
            firstDay: $firstDay,
            lastDay: max($firstDay, $lastDay),
            timezone: $event->timezone,
            place: $where !== '' ? $where : null,
            lines: [$this->translator->trans('event_calendar.look_again', ['%url%' => $url])],
            url: $url,
        );
    }

    private static function isOver(CalendarEntry $entry, DateTimeImmutable $now): bool
    {
        $endsAt = $entry->endsAt ?? $entry->startsAt;

        return $endsAt !== null ? $endsAt < $now : $entry->lastDay < self::dayOf($now, $entry->timezone);
    }

    private static function dayOf(DateTimeImmutable $moment, string $timezone): DateTimeImmutable
    {
        return new DateTimeImmutable($moment->setTimezone(new DateTimeZone($timezone))->format('Y-m-d'), new DateTimeZone('UTC'));
    }

    /**
     * Two people of one household share a calendar: each has an entry of their own (their tables differ)
     */
    private static function uid(string $what, string $playerId): string
    {
        return Uuid::uuid5($what, strtolower($playerId))->toString() . '@myspeedpuzzling.com';
    }
}
