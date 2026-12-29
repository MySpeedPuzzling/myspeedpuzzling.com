<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Repository\ResetPasswordRequestRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Value\AuthAuditEventType;

/**
 * Another address for an account, unconfirmed until its e-mail is answered. Who may do it is up to the handler that
 * calls: ChangeAccountEmailHandler asks for the password when there is one, CorrectUndeliverableEmailHandler for a first e-mail that came back.
 */
readonly final class ReplaceAccountEmail
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
        private ResetPasswordRequestRepository $resetPasswordRequestRepository,
        private AuthAuditRecorder $authAuditRecorder,
    ) {
    }

    /**
     * @throws EmailAlreadyRegistered
     */
    public function __invoke(UserAccount $userAccount, string $newEmail): void
    {
        $newEmail = UserAccount::canonicalizeEmail($newEmail);

        if ($newEmail === $userAccount->email) {
            return;
        }

        if ($this->userAccountRepository->findByEmail($newEmail) !== null) {
            throw new EmailAlreadyRegistered();
        }

        $previousEmail = $userAccount->email;
        $userAccount->changeEmail($newEmail);

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: AuthAuditEventType::EmailChangeRequested,
            userId: $userAccount->userId,
            email: $newEmail,
            metadata: ['previous_email' => $previousEmail],
        ));

        // A reset link already on its way to the OLD address must die with it. Losing
        // control of that mailbox is one of the reasons people change their address,
        // and reset tokens are bound to the account rather than to the address - so
        // without this, whoever holds the old inbox keeps an hour-long way back in.
        $this->resetPasswordRequestRepository->removeAllForUserAccount($userAccount);
    }
}
