<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StudioInviteNotFound;
use SpeedPuzzling\Web\Exceptions\StudioInviteRefused;
use SpeedPuzzling\Web\Message\LeaveStudio;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Results\EndedStudioGuest;
use SpeedPuzzling\Web\Value\StudioInviteStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The guest leaves the studio (LeaveStudio): `joined` → `ended`; one that ended already (a repeat, the host's "Thank you"
 * of the same moment) is answered as it is, one never joined is refused (`invite_not_open`). Never asks whether the round's
 * video is still on - leaving is always possible.
 */
#[AsMessageHandler]
readonly final class LeaveStudioHandler
{
    public function __construct(
        private StudioInviteRepository $studioInviteRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws StudioInviteNotFound
     * @throws StudioInviteRefused
     */
    public function __invoke(LeaveStudio $message): EndedStudioGuest
    {
        $invite = $this->studioInviteRepository->getInStudioForUpdate($message->inviteId);

        if ($invite->participant->id->toString() !== strtolower($message->participantId)) {
            throw new StudioInviteNotFound();
        }

        if ($invite->status === StudioInviteStatus::Joined) {
            $invite->end($this->clock->now());

            return new EndedStudioGuest($invite, wasOnAir: true);
        }

        if ($invite->status === StudioInviteStatus::Ended) {
            return new EndedStudioGuest($invite, wasOnAir: false);
        }

        throw StudioInviteRefused::because(StudioInviteRefused::NOT_OPEN);
    }
}
