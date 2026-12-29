<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\ConfirmEmailWithCode;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\ConfirmAccountEmail;
use SpeedPuzzling\Web\Services\EmailConfirmationCode;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The code of the confirmation e-mail, typed by the signed-in player. Only through CheckEmailConfirmationCode, which
 * counts the tries.
 */
#[AsMessageHandler]
readonly final class ConfirmEmailWithCodeHandler
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
        private EmailConfirmationCode $emailConfirmationCode,
        private ConfirmAccountEmail $confirmAccountEmail,
    ) {
    }

    public function __invoke(ConfirmEmailWithCode $message): bool
    {
        $userAccount = $this->userAccountRepository->findByUserId($message->userId);

        if ($userAccount === null || $this->emailConfirmationCode->matches($userAccount, $message->code) === false) {
            return false;
        }

        ($this->confirmAccountEmail)($userAccount);

        return true;
    }
}
