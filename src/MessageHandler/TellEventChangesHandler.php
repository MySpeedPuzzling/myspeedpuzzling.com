<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventAsTold;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Message\TellEventChanges;
use SpeedPuzzling\Web\Query\GetEventsOfPeopleNow;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\EventAsToldRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Results\EventComparison;
use SpeedPuzzling\Web\Results\EventOfPersonNow;
use SpeedPuzzling\Web\Results\UnreadableEventOfPerson;
use SpeedPuzzling\Web\Services\EventChangesToTell;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * Compares every event ahead with what each person going to it knows, and tells what is news once nobody edits any more
 * (docs/features/event-changed.md).
 *
 * One person's or one event's bad data stops nobody else: reading and comparing (GetEventsOfPeopleNow, EventChangesToTell)
 * write nothing and ask the database nothing, so whoever fails there is left out as they were. Writing is not caught: once a
 * statement or the flush fails, PostgreSQL refuses the rest of the transaction and the EntityManager is closed - so all of it
 * is taken back, nobody is half told, and the next run tells them.
 */
#[AsMessageHandler]
readonly final class TellEventChangesHandler
{
    /** Organisers edit many times in a row; the closer it is, the less may be waited */
    private const int QUIET_MINUTES = 15;
    private const int QUIET_MINUTES_SOON = 5;
    private const string SOON = '+3 hours';
    private const string AT_ONCE = '+20 minutes';

    /** By the clock of the event nobody is told in the night - unless it is about what happens in the next twelve hours */
    private const int DAY_BEGINS = 8;
    private const int DAY_ENDS = 21;
    private const string CAN_WAIT_FOR_THE_MORNING = '+12 hours';

    /** SendEventReminders ran in the same job, a moment before */
    private const string JUST_REMINDED = '-4 minutes';

    private const string IS_OVER_AFTER = '-1 day';

    /** An event that cannot be compared is said once a day, not every five minutes */
    private const string SAID_KEY_PREFIX = 'event-changes-unreadable-';
    private const int SAID_FOR_SECONDS = 86400;

    /** The first run ever meets everybody going anywhere: a part of them each time */
    private const int NEW_PEOPLE_AT_ONCE = 1000;

    public function __construct(
        private GetEventsOfPeopleNow $getEventsOfPeopleNow,
        private EventAsToldRepository $eventAsToldRepository,
        private NotificationRepository $notificationRepository,
        private CompetitionParticipantRepository $participantRepository,
        private ClockInterface $clock,
        private CacheItemPoolInterface $cache,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int how many people were told
     */
    public function __invoke(TellEventChanges $message): int
    {
        $now = $this->clock->now();

        foreach ($this->notificationRepository->unreadEventChangesOfEventsOver($now->modify(self::IS_OVER_AFTER)) as $notification) {
            $notification->readBy($now);
        }

        $compared = [];
        /** @var array<string, Throwable> $unreadable by event, the first of each */
        $unreadable = [];
        $told = 0;
        $new = 0;

        foreach ($this->getEventsOfPeopleNow->ofEverybody($now, $now->modify(self::JUST_REMINDED)) as $event) {
            if ($event instanceof UnreadableEventOfPerson) {
                $unreadable[$event->competitionId] ??= $event->why;

                if ($event->toldId !== null) {
                    // What they know stays, for when it can be read again
                    $compared[$event->toldId] = true;
                }

                continue;
            }

            if ($event->endsAt !== null && $event->endsAt < $now->modify(self::IS_OVER_AFTER)) {
                continue;
            }

            if ($event->toldId === null) {
                if ($new < self::NEW_PEOPLE_AT_ONCE) {
                    $this->eventAsToldRepository->start($event->playerId, $event->competitionId, $event->now);
                    $new++;
                }

                continue;
            }

            $compared[$event->toldId] = true;

            if ($event->known === null) {
                $this->eventAsToldRepository->find($event->toldId)?->takeAsKnown($event->now);

                continue;
            }

            try {
                $comparison = EventChangesToTell::compare($event, $event->known, $now);
            } catch (Throwable $why) {
                $unreadable[$event->competitionId] ??= $why;

                continue;
            }

            // Nearly everybody, every five minutes: nothing is loaded for them
            if ($comparison->changes === [] && $event->isWaiting === false && $comparison->meanwhile->isTheSameAs($event->known)) {
                continue;
            }

            $eventAsTold = $this->eventAsToldRepository->find($event->toldId);

            if ($eventAsTold !== null && $this->settle($eventAsTold, $event, $comparison, $now)) {
                $told++;
            }
        }

        // Not going any more, taken back into a draft, over: should they meet again, they begin anew
        foreach ($this->eventAsToldRepository->idsInUse() as $id) {
            if (!isset($compared[$id])) {
                $this->eventAsToldRepository->find($id)?->startAnew();
            }
        }

        $this->say($unreadable);

        return $told;
    }

    /**
     * One warning for all of them
     *
     * @param array<string, Throwable> $unreadable
     */
    private function say(array $unreadable): void
    {
        $new = [];

        foreach ($unreadable as $competitionId => $why) {
            $said = $this->cache->getItem(self::SAID_KEY_PREFIX . $competitionId);

            if ($said->isHit() === false) {
                $new[$competitionId] = $why;
                $this->cache->save($said->set(true)->expiresAfter(self::SAID_FOR_SECONDS));
            }
        }

        if ($new !== []) {
            $this->logger->warning('Some events could not be compared with what their people know: they hear of no change there', [
                'exception' => array_first($new),
                'competitionIds' => array_keys($new),
            ]);
        }
    }

    private function settle(EventAsTold $eventAsTold, EventOfPersonNow $event, EventComparison $comparison, DateTimeImmutable $now): bool
    {
        if ($comparison->changes === []) {
            $eventAsTold->takeAsKnown($comparison->meanwhile);

            return false;
        }

        $eventAsTold->waitWith($comparison->fingerprint, $comparison->meanwhile, $now);

        if ($eventAsTold->waitingSince === null || $this->isTimeToTell($eventAsTold->waitingSince, $event, $comparison, $now) === false) {
            return false;
        }

        $line = $eventAsTold->notification;

        if ($line?->targetCompetitionParticipant?->id->toString() === $event->participantId) {
            // What an unread line said is still to be read: before it is new again
            $eventAsTold->tell($comparison->changes, $comparison->afterwards, $line);
            $line->happenedAgain($now);

            return true;
        }

        $line = new Notification(
            id: Uuid::uuid7(),
            player: $eventAsTold->player,
            type: NotificationType::EventChanged,
            notifiedAt: $now,
            targetCompetitionParticipant: $this->participantRepository->get($event->participantId),
        );
        $this->notificationRepository->save($line);
        $eventAsTold->tell($comparison->changes, $comparison->afterwards, $line);

        return true;
    }

    private function isTimeToTell(DateTimeImmutable $quietSince, EventOfPersonNow $event, EventComparison $comparison, DateTimeImmutable $now): bool
    {
        $soonest = $comparison->soonest;
        $hour = (int) $now->setTimezone($event->zone)->format('G');

        if (($hour < self::DAY_BEGINS || $hour >= self::DAY_ENDS) && ($soonest === null || $soonest > $now->modify(self::CAN_WAIT_FOR_THE_MORNING))) {
            return false;
        }

        $quietMinutes = match (true) {
            $soonest === null => self::QUIET_MINUTES,
            $soonest <= $now->modify(self::AT_ONCE) => 0,
            $soonest <= $now->modify(self::SOON) => self::QUIET_MINUTES_SOON,
            default => self::QUIET_MINUTES,
        };

        return $quietSince <= $now->modify("-{$quietMinutes} minutes");
    }
}
