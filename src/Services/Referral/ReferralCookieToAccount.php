<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Referral;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RememberReferral;
use SpeedPuzzling\Web\Value\ReferralCookie;
use SpeedPuzzling\Web\Value\ReferralSource;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Copies the referral link this browser or app remembers to the signed-in player's account, so it counts wherever they
 * become a member. Safe to repeat - an older link never replaces a newer one. Never breaks a sign-in or a checkout.
 */
readonly final class ReferralCookieToAccount
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function copy(Request $request, string $playerId): void
    {
        $cookie = ReferralCookie::fromRequest($request);

        if ($cookie === null) {
            return;
        }

        try {
            $this->messageBus->dispatch(new RememberReferral($playerId, $cookie->code, ReferralSource::Link, $cookie->clickedAt));
        } catch (\Throwable $e) {
            $this->logger->warning('A referral link could not be saved to the account', ['exception' => $e]);
        }
    }
}
