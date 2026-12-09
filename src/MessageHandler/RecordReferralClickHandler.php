<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ReferralClick;
use SpeedPuzzling\Web\Message\RecordReferralClick;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\ReferralClickRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RecordReferralClickHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private ReferralClickRepository $referralClickRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordReferralClick $message): void
    {
        $affiliate = $this->playerRepository->get($message->affiliatePlayerId);

        $this->referralClickRepository->save(new ReferralClick(
            id: Uuid::uuid7(),
            affiliatePlayer: $affiliate,
            clickedAt: $this->clock->now(),
        ));
    }
}
