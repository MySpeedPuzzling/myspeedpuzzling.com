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
    public function __construct(
        private GuestRegistrationRepository $guestRegistrationRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PruneGuestRegistrations $message): int
    {
        return $this->guestRegistrationRepository->deleteUnconfirmedRequestedBefore(
            $this->clock->now()->modify(sprintf('-%d hours', GuestRegistration::CONFIRM_WITHIN_HOURS)),
        );
    }
}
