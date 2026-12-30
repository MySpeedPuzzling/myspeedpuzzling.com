<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CurrentPasswordDoesNotMatch;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Exceptions\UserAccountNotFound;
use SpeedPuzzling\Web\Message\ChangeAccountEmail;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\ReplaceAccountEmail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Change the account's email address (issue #147). The address is the login
 * identifier and the destination of every rescue link, so changing it needs the
 * current password - a hijacked session must not be able to take the account
 * away from its owner. An account that signs in with Google, Apple… only has no
 * password to ask for: there the session is enough, as it is for adding one.
 *
 * The new address starts unverified (UserAccount::changeEmail resets
 * email_verified_at) and any outstanding verification link dies with the old
 * address, since the token binds the address it was issued for. The caller sends
 * a fresh one.
 */
#[AsMessageHandler]
final readonly class ChangeAccountEmailHandler
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private ReplaceAccountEmail $replaceAccountEmail,
    ) {
    }

    /**
     * @throws UserAccountNotFound
     * @throws CurrentPasswordDoesNotMatch
     * @throws EmailAlreadyRegistered
     */
    public function __invoke(ChangeAccountEmail $message): void
    {
        $userAccount = $this->userAccountRepository->findByUserId($message->userId);

        if ($userAccount === null) {
            throw new UserAccountNotFound();
        }

        // Without a password being signed in is the proof, as for adding one (SetAccountPassword)
        if (
            $userAccount->password !== null
            && ($message->currentPassword === null || !$this->passwordHasher->isPasswordValid($userAccount, $message->currentPassword))
        ) {
            throw new CurrentPasswordDoesNotMatch();
        }

        ($this->replaceAccountEmail)($userAccount, $message->newEmail);
    }
}
