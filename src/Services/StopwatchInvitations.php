<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Entity\StopwatchPerson;
use SpeedPuzzling\Web\Message\InviteToStopwatch;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The invitations to a shared stopwatch (docs/features/stopwatch.md "The invitation")
 */
readonly final class StopwatchInvitations
{
    public function __construct(
        private NotificationRepository $notificationRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * Only asks for it: whoever tapped never waits for a message, and nothing here knows whether one goes out (InviteToStopwatchHandler)
     *
     * @param list<StopwatchPerson> $people
     */
    public function send(Stopwatch $stopwatch, array $people): void
    {
        if ($stopwatch->isShared() === false) {
            return;
        }

        foreach ($people as $person) {
            if ($person->canBeInvited()) {
                $this->messageBus->dispatch(new InviteToStopwatch($person->id->toString()), [new DispatchAfterCurrentBusStamp()]);
            }
        }
    }

    /**
     * They are not in it any more. Their row of the list still remembers that they were told once
     */
    public function takeBack(StopwatchPerson $person): void
    {
        foreach ($this->ofPerson($person) as $invitation) {
            $this->notificationRepository->remove($invitation);
        }
    }

    public function goOnWith(Stopwatch $old, Stopwatch $new): void
    {
        foreach ($this->notificationRepository->invitationsTo($old) as $invitation) {
            $invitation->goesOnWith($new);
        }
    }

    /**
     * @return list<\SpeedPuzzling\Web\Entity\Notification>
     */
    public function ofPerson(StopwatchPerson $person): array
    {
        return $person->player === null || $person->invitedAt === null ? [] : $this->notificationRepository->invitationsTo($person->stopwatch, $person->player);
    }
}
