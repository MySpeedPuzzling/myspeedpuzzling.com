<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\WithdrawVenueCheckIn;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A waiting check-in withdrawn by its own browser (WithdrawVenueCheckIn) - one already answered stays as it is.
 * Answers whether it withdrew one.
 */
#[AsMessageHandler]
readonly final class WithdrawVenueCheckInHandler
{
    public function __construct(
        private OnlineCheckInRequestRepository $requestRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(WithdrawVenueCheckIn $message): bool
    {
        $checkIn = $this->requestRepository->findByWaitToken($message->waitToken);

        if ($checkIn === null || $checkIn->competition->id->toString() !== $message->competitionId) {
            return false;
        }

        // The page loaded it before the lock - a host may have answered since
        $this->requestRepository->refresh($checkIn);

        if ($checkIn->isPending() === false) {
            return false;
        }

        $checkIn->withdraw($this->clock->now());

        return true;
    }
}
