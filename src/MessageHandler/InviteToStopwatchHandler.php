<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\InviteToStopwatch;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchSameClock;
use SpeedPuzzling\Web\Services\StopwatchTogether;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * "Eva wants to puzzle with you" (docs/features/stopwatch.md "The invitation"). Whatever keeps the message back is written down
 * nowhere: the owner must not find out that somebody blocked them or wants no messages
 */
#[AsMessageHandler]
readonly final class InviteToStopwatchHandler
{
    public function __construct(
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private NotificationRepository $notificationRepository,
        private GetUserBlocks $getUserBlocks,
        private StopwatchTogether $stopwatchTogether,
        private StopwatchSameClock $stopwatchSameClock,
        private RateLimiterFactoryInterface $stopwatchInvitationsSenderLimiter,
        private RateLimiterFactoryInterface $stopwatchInvitationsPairLimiter,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(InviteToStopwatch $message): void
    {
        $person = $this->stopwatchPersonRepository->find($message->personId);

        // The stopwatch was deleted
        if ($person === null) {
            return;
        }

        try {
            // First the stopwatch, like everybody who changes its people: the other way round this and "Back to 0:00" wait for each other
            $stopwatch = $this->stopwatchRepository->getForPeople($person->stopwatch->id->toString());
        } catch (StopwatchNotFound) {
            // Set back to 0:00 at this moment: their row goes on with the new one
            $this->messageBus->dispatch($message);

            return;
        }

        $now = $this->clock->now();
        $person = $this->stopwatchPersonRepository->findAsItIsNow($person);

        if ($person?->player === null || $person->canBeInvited() === false || $person->stopwatch->id->equals($stopwatch->id) === false || $this->stopwatchSameClock->mayBeJoined($stopwatch, $now) === false) {
            return;
        }

        $sender = $stopwatch->player;
        $receiver = $person->player;

        // Counted before anything about the receiver is asked, so that what is left of the number says nothing - and apart from the
        // rows, which go with the stopwatch: prepared, invited and deleted again and again it would start at nought every time
        if (
            $this->stopwatchInvitationsSenderLimiter->create($sender->id->toString())->consume()->isAccepted() === false
            || $this->stopwatchInvitationsPairLimiter->create($sender->id->toString() . '|' . $receiver->id->toString())->consume()->isAccepted() === false
        ) {
            return;
        }

        if (
            $this->stopwatchTogether->isOnFor($receiver) === false
            || $receiver->allowStopwatchInvitations === false
            || $this->getUserBlocks->blockedEitherWay($receiver->id->toString(), [$sender->id->toString()]) !== []
        ) {
            return;
        }

        $person->isInvited($now);
        $this->notificationRepository->save(new Notification(
            Uuid::uuid7(),
            $receiver,
            NotificationType::StopwatchTogether,
            $now,
            actorPlayer: $sender,
            targetStopwatch: $stopwatch,
        ));
    }
}
