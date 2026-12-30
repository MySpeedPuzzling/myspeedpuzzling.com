<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Message\SendEventReminders;
use SpeedPuzzling\Web\Query\GetDueEventReminders;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\DueEventReminder;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reminders of rounds and events (docs/features/event-reminders.md). One nobody opened stops being new once it is over: it
 * would count as unread news of a round played long ago.
 */
#[AsMessageHandler]
readonly final class SendEventRemindersHandler
{
    private const string ROUND_IS_OLD_AFTER = '-2 hours';
    private const string EVENT_IS_OLD_AFTER = '-36 hours';

    public function __construct(
        private GetDueEventReminders $getDueEventReminders,
        private NotificationRepository $notificationRepository,
        private PlayerRepository $playerRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionRoundRepository $roundRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int how many reminders were written
     */
    public function __invoke(SendEventReminders $message): int
    {
        $now = $this->clock->now();

        $old = [
            ...$this->notificationRepository->unreadOfParticipantsOlderThan(NotificationType::RoundStartsSoon, $now->modify(self::ROUND_IS_OLD_AFTER)),
            ...$this->notificationRepository->unreadOfParticipantsOlderThan(NotificationType::EventTomorrow, $now->modify(self::EVENT_IS_OLD_AFTER)),
        ];

        foreach ($old as $notification) {
            $notification->readBy($now);
        }

        $rounds = $this->getDueEventReminders->roundsStartingSoon($now);
        $events = $this->getDueEventReminders->eventsTomorrow($now);

        foreach ($rounds as $due) {
            $this->remind($due, NotificationType::RoundStartsSoon);
        }

        foreach ($events as $due) {
            $this->remind($due, NotificationType::EventTomorrow);
        }

        return count($rounds) + count($events);
    }

    private function remind(DueEventReminder $due, NotificationType $type): void
    {
        $this->notificationRepository->save(new Notification(
            id: Uuid::uuid7(),
            player: $this->playerRepository->get($due->playerId),
            type: $type,
            notifiedAt: $this->clock->now(),
            targetCompetitionRound: $due->roundId !== null ? $this->roundRepository->get($due->roundId) : null,
            targetCompetitionParticipant: $this->participantRepository->get($due->participantId),
        ));
    }
}
