<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RevokeRememberMeCookies;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RevokeRememberMeCookiesHandler
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
    ) {
    }

    public function __invoke(RevokeRememberMeCookies $message): void
    {
        // Deleted meanwhile: no account, no cookie that could sign into it
        $this->userAccountRepository->findByUserId($message->userId)?->revokeRememberMeCookies();
    }
}
