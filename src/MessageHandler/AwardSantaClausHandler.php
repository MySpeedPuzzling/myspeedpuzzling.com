<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\Badge;
use SpeedPuzzling\Web\Exceptions\VoucherPurchaseNotFound;
use SpeedPuzzling\Web\Message\AwardSantaClaus;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Repository\BadgeRepository;
use SpeedPuzzling\Web\Repository\VoucherPurchaseRepository;
use SpeedPuzzling\Web\Services\Progression\PlayerProgressionLock;
use SpeedPuzzling\Web\Value\BadgeType;
use SpeedPuzzling\Web\Value\SantaClausAchievement;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The buyer of a gift voucher purchase paid in December earns Santa Claus, dated at the payment - unrevealed, so it
 * reaches them like any new achievement (the reveal invite on the Hub and in the digest). Once for ever: a player who
 * holds it already gets nothing more. A refunded purchase earns nothing; one refunded later keeps the achievement.
 * Points: the evaluation dispatched after it re-anchors `player.achievement_points` (no condition decides Santa
 * Claus, so the evaluation never removes it).
 */
#[AsMessageHandler]
readonly final class AwardSantaClausHandler
{
    public function __construct(
        private VoucherPurchaseRepository $voucherPurchaseRepository,
        private BadgeRepository $badgeRepository,
        private PlayerProgressionLock $playerProgressionLock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws VoucherPurchaseNotFound
     */
    public function __invoke(AwardSantaClaus $message): void
    {
        $purchase = $this->voucherPurchaseRepository->get($message->voucherPurchaseId);
        $buyer = $purchase->player;

        if ($buyer === null || $purchase->refundedAt !== null) {
            return;
        }

        if (SantaClausAchievement::earnedBy($buyer, $purchase->paidAt) === false) {
            return;
        }

        $playerId = $buyer->id->toString();

        // Two purchases recorded at once must not both insert it (the unique index would fail the second one)
        $this->playerProgressionLock->lock([$playerId]);

        if ($this->badgeRepository->findByPlayerAndType($playerId, BadgeType::SantaClaus) !== []) {
            return;
        }

        $this->badgeRepository->save(Badge::earn($buyer, BadgeType::SantaClaus, $purchase->paidAt, null));
        $this->messageBus->dispatch(new RecalculateBadgesForPlayer($playerId));
    }
}
