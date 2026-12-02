<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RevokeAppleSignInTokens;
use SpeedPuzzling\Web\Services\SocialLogin\AppleSignInTokenRevoker;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RevokeAppleSignInTokensHandler
{
    public function __construct(
        private AppleSignInTokenRevoker $revoker,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RevokeAppleSignInTokens $message): void
    {
        foreach ($message->refreshTokens as $refreshToken) {
            try {
                $this->revoker->revoke($refreshToken);
            } catch (\Throwable $exception) {
                // The account is gone already; the player can still remove the app at account.apple.com
                $this->logger->warning('Could not revoke the Sign in with Apple token of a deleted account', [
                    'player_id' => $message->playerId,
                    'exception' => $exception,
                ]);
            }
        }
    }
}
