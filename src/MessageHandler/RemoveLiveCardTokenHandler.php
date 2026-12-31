<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RemoveLiveCardToken;
use SpeedPuzzling\Web\Repository\LiveCardTokenRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveLiveCardTokenHandler
{
    public function __construct(
        private LiveCardTokenRepository $liveCardTokenRepository,
    ) {
    }

    public function __invoke(RemoveLiveCardToken $message): void
    {
        $token = $this->liveCardTokenRepository->find($message->liveCardTokenId);

        if ($token === null || $token->token !== $message->token) {
            return;
        }

        $this->liveCardTokenRepository->delete($token);
    }
}
