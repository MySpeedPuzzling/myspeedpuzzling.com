<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Message\LookAtRoundCard;
use SpeedPuzzling\Web\Message\SendEventReminders;
use SpeedPuzzling\Web\Query\GetDueEventReminders;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\RoundCardRepository;
use SpeedPuzzling\Web\Results\DueEventReminder;
use SpeedPuzzling\Web\Services\LiveCard\LiveCardPushSwitch;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Reminders of rounds and events (docs/features/event-reminders.md). One nobody opened stops being new once it is over: it
 * would count as unread news of a round played long ago.
 */
#[AsMessageHandler]
readonly final class SendEventRemindersHandler
{
    private const string ROUND_IS_OLD_AFTER = '-2 hours';
    private const string EVENT_IS_OLD_AFTER = '-36 hours';
    private const string LOOK_IS_LOST_AFTER = '-3 minutes';

    public function __construct(
        private GetDueEventReminders $getDueEventReminders,
        private NotificationRepository $notificationRepository,
        private PlayerRepository $playerRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionRoundRepository $roundRepository,
        private RoundCardRepository $roundCardRepository,
        private LiveCardPushSwitch $liveCardPushSwitch,
        private MessageBusInterface $messageBus,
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

        $this->lookAtCards($rounds, $now);

        return count($rounds) + count($events);
    }

    /**
     * The card of the round comes with its reminder, one message per round (docs/features/mobile-apps/lock-screen.md "A round").
     * A round whose own next look was lost is taken up again here
     *
     * @param list<DueEventReminder> $rounds
     */
    private function lookAtCards(array $rounds, DateTimeImmutable $now): void
    {
        if ($this->liveCardPushSwitch->isOn === false) {
            return;
        }

        $reminded = [];

        foreach ($this->roundCardRepository->findOverdue($now->modify(self::LOOK_IS_LOST_AFTER)) as $card) {
            $reminded[$card->round->id->toString()] = [];
        }

        foreach ($rounds as $due) {
            if ($due->roundId !== null) {
                $reminded[$due->roundId][] = $due->playerId;
            }
        }

        foreach ($reminded as $roundId => $playerIds) {
            $this->messageBus->dispatch(new LookAtRoundCard($roundId, remindedPlayerIds: $playerIds));
        }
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
