<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Exceptions\EmailNeedsNoCorrection;
use SpeedPuzzling\Web\Exceptions\UserAccountNotFound;
use SpeedPuzzling\Web\Message\CorrectUndeliverableEmail;
use SpeedPuzzling\Web\Repository\EmailSuppressionRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\ReplaceAccountEmail;
use SpeedPuzzling\Web\Value\EmailBounceReason;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Corrects the address of a new account whose first e-mail came back (docs/features/email-confirmation.md) - without the
 * password: a mistyped address, minutes after signing up, with nobody behind it to protect. An account that signed up with
 * Google or Facebook has no password at all and would have no way out otherwise.
 *
 * Only that case: never confirmed since signing up, and the receiving side said the address is wrong. Everything else
 * goes through ChangeAccountEmail.
 */
#[AsMessageHandler]
readonly final class CorrectUndeliverableEmailHandler
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
        private EmailSuppressionRepository $emailSuppressionRepository,
        private ReplaceAccountEmail $replaceAccountEmail,
    ) {
    }

    /**
     * @throws UserAccountNotFound
     * @throws EmailNeedsNoCorrection
     * @throws EmailAlreadyRegistered
     */
    public function __invoke(CorrectUndeliverableEmail $message): void
    {
        $userAccount = $this->userAccountRepository->findByUserId($message->userId);

        if ($userAccount === null) {
            throw new UserAccountNotFound();
        }

        $suppression = $this->emailSuppressionRepository->findByEmail($userAccount->email);
        $reason = $suppression === null
            ? null
            : EmailBounceReason::ofSuppression($suppression->source, $suppression->bounceSubType, $suppression->diagnosticCode);

        if ($userAccount->emailConfirmationDue === false || $reason?->provesTheAddressWrong() !== true) {
            throw new EmailNeedsNoCorrection();
        }

        ($this->replaceAccountEmail)($userAccount, $message->newEmail);
    }
}
