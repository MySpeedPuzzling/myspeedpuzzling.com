<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\AccountEmailChange;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Message\SendEmailChangeNotice;
use SpeedPuzzling\Web\Repository\AccountDeletionRequestRepository;
use SpeedPuzzling\Web\Repository\AccountEmailChangeRepository;
use SpeedPuzzling\Web\Repository\EmailSuppressionRepository;
use SpeedPuzzling\Web\Repository\LoginLinkRequestRepository;
use SpeedPuzzling\Web\Repository\ResetPasswordRequestRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use SpeedPuzzling\Web\Value\EmailBounceReason;
use SpeedPuzzling\Web\Value\EmailChangeUndoToken;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Another address for an account, unconfirmed until its e-mail is answered. Who may do it is up to the handler that
 * calls: ChangeAccountEmailHandler asks for the password when there is one, CorrectUndeliverableEmailHandler for a first e-mail that came back.
 *
 * The address it had is told and can take the account back for a few days (docs/features/auth-hardening/email-change-notice.md).
 */
readonly final class ReplaceAccountEmail
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
        private ResetPasswordRequestRepository $resetPasswordRequestRepository,
        private LoginLinkRequestRepository $loginLinkRequestRepository,
        private AccountDeletionRequestRepository $accountDeletionRequestRepository,
        private AccountEmailChangeRepository $accountEmailChangeRepository,
        private EmailSuppressionRepository $emailSuppressionRepository,
        private AuthAuditRecorder $authAuditRecorder,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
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

        $now = $this->clock->now();

        if (
            $this->userAccountRepository->findByEmail($newEmail) !== null
            || $this->accountEmailChangeRepository->isHeldForAnotherAccount($newEmail, $now, $userAccount)
        ) {
            throw new EmailAlreadyRegistered();
        }

        $previousEmail = $userAccount->email;
        $previousEmailWasConfirmed = $userAccount->emailVerifiedAt !== null;
        $userAccount->changeEmail($newEmail);

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: AuthAuditEventType::EmailChangeRequested,
            userId: $userAccount->userId,
            email: $newEmail,
            metadata: ['previous_email' => $previousEmail],
        ));

        // What is already on its way to the OLD address must die with it. Losing control of that mailbox is one of the
        // reasons people change their address, and these are bound to the account rather than to the address - so without
        // this, whoever holds the old inbox keeps a silent way back in. (The undo below is loud: the new address is told.)
        $this->resetPasswordRequestRepository->removeAllForUserAccount($userAccount);
        $this->loginLinkRequestRepository->removeAllForUserAccount($userAccount);
        $this->accountDeletionRequestRepository->removeAllForUserAccount($userAccount);

        if ($previousEmailWasConfirmed && $this->isDead($previousEmail) === false) {
            $this->tellThePreviousAddress($userAccount, $previousEmail);
        }
    }

    private function tellThePreviousAddress(UserAccount $userAccount, string $previousEmail): void
    {
        $now = $this->clock->now();
        $token = EmailChangeUndoToken::generate();

        // The week of grace lets an old link say "too late" instead of "unknown"
        $this->accountEmailChangeRepository->removeOverBefore($now->modify('-1 week'));
        $this->accountEmailChangeRepository->save(new AccountEmailChange(
            Uuid::uuid7(),
            $userAccount,
            $previousEmail,
            $token->selector,
            $token->hashedVerifier(),
            $now,
            $now->modify(sprintf('+%d days', AccountEmailChange::UNDO_DAYS)),
        ));

        $this->messageBus->dispatch(
            new SendEmailChangeNotice(
                userId: $userAccount->userId,
                previousEmail: $previousEmail,
                newEmail: $userAccount->email,
                changedAt: $now,
                undoToken: $token->toString(),
            ),
            [new DispatchAfterCurrentBusStamp()],
        );
    }

    /**
     * Its server said nobody is there, or the team blocked it: a notice would only bounce once more. Any other refusal (a
     * full inbox, a spam filter) proves nothing about the address, and its owner is told.
     */
    private function isDead(string $email): bool
    {
        $suppression = $this->emailSuppressionRepository->findByEmail($email);

        if ($suppression === null) {
            return false;
        }

        return $suppression->blocksAllMail()
            || EmailBounceReason::ofSuppression($suppression->source, $suppression->bounceSubType, $suppression->diagnosticCode)?->provesTheAddressWrong() === true;
    }
}
