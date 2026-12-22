<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PendingReferral;
use SpeedPuzzling\Web\Message\ForgetReferral;
use SpeedPuzzling\Web\Repository\PendingReferralRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\ReferralSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The row stays without an affiliate: the link's cookie of this or another device is older and never brings it back
 */
#[AsMessageHandler]
readonly final class ForgetReferralHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PendingReferralRepository $pendingReferralRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(ForgetReferral $message): void
    {
        $now = $this->clock->now();
        $pending = $this->pendingReferralRepository->findByPlayerId($message->playerId);

        if ($pending !== null) {
            $pending->remember(null, ReferralSource::Code, $now);

            return;
        }

        $player = $this->playerRepository->get($message->playerId);
        $this->pendingReferralRepository->save(new PendingReferral(Uuid::uuid7(), $player, null, ReferralSource::Code, $now));
    }
}
