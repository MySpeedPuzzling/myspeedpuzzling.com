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
    // Far above what an hour brings (600 per event in 10 minutes is a flood) - the rest goes in the next run
    private const int LIMIT = 5000;

    public function __construct(
        private GuestRegistrationRepository $guestRegistrationRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PruneGuestRegistrations $message): int
    {
        $before = $this->clock->now()->modify(sprintf('-%d hours', GuestRegistration::CONFIRM_WITHIN_HOURS));
        $registrations = $this->guestRegistrationRepository->unconfirmedRequestedBefore($before, self::LIMIT);

        foreach ($registrations as $registration) {
            $this->guestRegistrationRepository->delete($registration);
        }

        return count($registrations);
    }
}
