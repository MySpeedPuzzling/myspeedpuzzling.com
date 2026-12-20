<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlinePairingCodeNotUsable;
use SpeedPuzzling\Web\Message\RedeemOnlinePairingCode;
use SpeedPuzzling\Web\Repository\OnlinePairingCodeRepository;
use SpeedPuzzling\Web\Value\OnlinePairingCodeText;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A typed pairing code becomes the participant's personal link (docs/features/online-competitions/venue.md §4) - once:
 * the row is locked and used up in this transaction, so two devices typing it at the same moment never both get the
 * link. The row keeps which two devices it paired (OnlineDevicePairs). One refusal for every reason (OnlinePairingCodeNotUsable).
 */
#[AsMessageHandler]
readonly final class RedeemOnlinePairingCodeHandler
{
    public function __construct(
        private OnlinePairingCodeRepository $onlinePairingCodeRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlinePairingCodeNotUsable
     */
    public function __invoke(RedeemOnlinePairingCode $message): string
    {
        $code = OnlinePairingCodeText::normalize($message->code);
        $now = $this->clock->now();

        if ($code === null) {
            throw new OnlinePairingCodeNotUsable();
        }

        $pairing = $this->onlinePairingCodeRepository->findUsableForUpdate(OnlinePairingCodeText::hash($code), $now);
        $participant = $pairing?->participant;
        $token = $participant?->onlineToken;

        if ($pairing === null || $participant === null || $token === null || $participant->isDeleted() || hash_equals($pairing->tokenHash, hash('sha256', $token)) === false) {
            throw new OnlinePairingCodeNotUsable();
        }

        $pairing->use($now, $message->deviceId);

        return $token;
    }
}
