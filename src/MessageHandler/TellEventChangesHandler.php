<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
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
use SpeedPuzzling\Web\Services\EventChangesToTell;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Compares every event ahead with what each person going to it knows, and tells what is news once nobody edits any more
 * (docs/features/event-changed.md).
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

    /** The first run ever meets everybody going anywhere: a part of them each time */
    private const int NEW_PEOPLE_AT_ONCE = 1000;

    public function __construct(
        private GetEventsOfPeopleNow $getEventsOfPeopleNow,
        private EventAsToldRepository $eventAsToldRepository,
        private NotificationRepository $notificationRepository,
        private CompetitionParticipantRepository $participantRepository,
        private ClockInterface $clock,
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
        $told = 0;
        $new = 0;

        foreach ($this->getEventsOfPeopleNow->ofEverybody($now, $now->modify(self::JUST_REMINDED)) as $event) {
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

            $comparison = EventChangesToTell::compare($event, $event->known, $now);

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

        return $told;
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
