<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Referral;
use SpeedPuzzling\Web\Exceptions\ReferralNotFound;
use SpeedPuzzling\Web\Message\AttributeReferral;
use SpeedPuzzling\Web\Repository\PendingReferralRepository;
use SpeedPuzzling\Web\Repository\ReferralRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AttributeReferralHandler
{
    public function __construct(
        private ReferralRepository $referralRepository,
        private PendingReferralRepository $pendingReferralRepository,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(AttributeReferral $message): void
    {
        $now = $this->clock->now();
        $pending = $this->pendingReferralRepository->findByPlayerId($message->subscriberPlayerId);

        if ($pending === null || $pending->affiliatePlayer === null || !$pending->isAlive($now)) {
            return;
        }

        // One affiliate per subscriber, for good
        try {
            $this->referralRepository->getBySubscriberId($message->subscriberPlayerId);

            return;
        } catch (ReferralNotFound) {
            // Good, no existing referral
        }

        if (!$pending->affiliatePlayer->isInReferralProgram()) {
            $this->logger->info('Player is not in referral program, skipping attribution', [
                'affiliate_player_id' => $pending->affiliatePlayer->id->toString(),
            ]);

            return;
        }

        $this->referralRepository->save(new Referral(
            id: Uuid::uuid7(),
            subscriber: $pending->player,
            affiliatePlayer: $pending->affiliatePlayer,
            source: $pending->source,
            createdAt: $now,
        ));
        $this->pendingReferralRepository->delete($pending);
    }
}
