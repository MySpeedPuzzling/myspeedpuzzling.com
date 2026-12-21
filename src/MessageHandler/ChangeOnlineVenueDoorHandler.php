<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineVenueNotFound;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueDoor;
use SpeedPuzzling\Web\Message\ForgetOnlineVenueDevices;
use SpeedPuzzling\Web\Message\RenewOnlineVenueDoorKey;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The venue's door, its QR code key and its remembered devices (docs/features/online-competitions/venue.md §3 "As built:
 * the door") - all three work from the next request on
 */
readonly final class ChangeOnlineVenueDoorHandler
{
    public function __construct(
        private OnlineVenueRepository $venueRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineVenueNotFound
     */
    #[AsMessageHandler]
    public function door(ChangeOnlineVenueDoor $message): void
    {
        $venue = $this->venueRepository->findOfOrganization($message->organizationId) ?? throw new OnlineVenueNotFound();
        $venue->changeDoor($message->door);
    }

    /**
     * @throws OnlineVenueNotFound
     */
    #[AsMessageHandler]
    public function newKey(RenewOnlineVenueDoorKey $message): void
    {
        $venue = $this->venueRepository->findOfOrganization($message->organizationId) ?? throw new OnlineVenueNotFound();
        $venue->newDoorKey();
    }

    /**
     * @throws OnlineVenueNotFound
     */
    #[AsMessageHandler]
    public function forgetDevices(ForgetOnlineVenueDevices $message): void
    {
        $venue = $this->venueRepository->findOfOrganization($message->organizationId) ?? throw new OnlineVenueNotFound();
        $venue->forgetDevices($this->clock->now());
    }
}
