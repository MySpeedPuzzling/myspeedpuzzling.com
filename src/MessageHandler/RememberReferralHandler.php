<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PendingReferral;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\ReferralNotFound;
use SpeedPuzzling\Web\Message\RememberReferral;
use SpeedPuzzling\Web\Repository\PendingReferralRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\ReferralRepository;
use SpeedPuzzling\Web\Value\ReferralSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The newest link wins, a typed code beats every link while it is remembered, and what the player removed stays removed
 * until they open a link again. Whoever is somebody's supporter already has nothing to remember.
 */
#[AsMessageHandler]
readonly final class RememberReferralHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private ReferralRepository $referralRepository,
        private PendingReferralRepository $pendingReferralRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RememberReferral $message): void
    {
        try {
            $player = $this->playerRepository->get($message->playerId);
            $affiliate = $this->playerRepository->getByCode($message->code);
        } catch (PlayerNotFound) {
            return;
        }

        if (!$affiliate->isInReferralProgram() || $affiliate->id->equals($player->id)) {
            return;
        }

        try {
            $this->referralRepository->getBySubscriberId($message->playerId);

            return;
        } catch (ReferralNotFound) {
            // Nobody's supporter yet
        }

        $now = $this->clock->now();
        $at = min($message->at ?? $now, $now);

        if (!PendingReferral::isWithinLifetime($at, $now)) {
            return;
        }

        $pending = $this->pendingReferralRepository->findByPlayerId($message->playerId);

        if ($pending === null) {
            $this->pendingReferralRepository->save(new PendingReferral(Uuid::uuid7(), $player, $affiliate, $message->source, $at));

            return;
        }

        if ($message->source !== ReferralSource::Code) {
            $typedCodeHolds = $pending->isAlive($now) && $pending->source === ReferralSource::Code;

            if ($message->at === null || $typedCodeHolds || $at <= $pending->rememberedAt) {
                return;
            }
        }

        $pending->remember($affiliate, $message->source, $at);
    }
}
