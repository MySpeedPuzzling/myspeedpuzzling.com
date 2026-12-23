<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Message\PruneGuestRegistrations;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class PruneGuestRegistrationsHandler
{
    /**
     * The link is dead on time (GuestRegistration::isExpired()); the row goes a little later. Somebody confirming in the last
     * second of the day is let in, and the deletion - which runs without the event's lock - must not take the row away from
     * under that confirmation while it is still at work.
     */
    private const int GRACE_MINUTES = 15;

    public function __construct(
        private GuestRegistrationRepository $guestRegistrationRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PruneGuestRegistrations $message): int
    {
        return $this->guestRegistrationRepository->deleteUnconfirmedRequestedBefore(
            $this->clock->now()->modify(sprintf('-%d hours -%d minutes', GuestRegistration::CONFIRM_WITHIN_HOURS, self::GRACE_MINUTES)),
        );
    }
}
