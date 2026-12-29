<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[Entity]
class UserAccount implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $password = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $emailVerifiedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $lastLoginAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $legacyAuth0 = false;

    /**
     * Bumped by every sign-out - atomically in SQL, RevokeRememberMeCookiesHandler says why. Part of the remember-me cookie's signature through
     * getRememberMeSignatureSecret(), so a sign-out kills every remember-me cookie minted before it - including the
     * copy a request still in flight carries, which would otherwise sign the player straight back in.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::INTEGER, options: ['default' => 0])]
    public int $rememberMeGeneration = 0;

    /**
     * Every session was opened under one number and ends when it changes (UserAccountProvider::refreshUser()). A new
     * password ends sessions by itself, but only those of an account that had one
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::INTEGER, options: ['default' => 0])]
    public int $sessionGeneration = 0;

    /**
     * Registered since the first e-mail counts (docs/features/email-confirmation.md) and never confirmed any address:
     * a first e-mail that came back asks for another address before anything else, and the free trial waits for the
     * confirmation. Over for good with the first confirmation. False for every account from before, so the rule can never
     * lock one of them.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $emailConfirmationDue = false;

    /**
     * The newest confirmation e-mail was asked for. The e-mail itself leaves from the queue a moment later, so this and
     * not the audit log says whether a bounce is an answer to it
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $emailConfirmationSentAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(unique: true)]
        public string $userId,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(unique: true)]
        public string $email,
        #[Immutable]
        #[Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $registeredAt,
    ) {
        $this->email = self::canonicalizeEmail($email);
    }

    public static function canonicalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Upsert step of the one-off Auth0 import (2026-07-30, issue #147; the command
     * was removed with the Auth0 stack in Phase 6). Kept because it defines what an
     * imported account looks like - legacy flag, original bcrypt hash, verified flag
     * - and the test/dev login helpers reproduce exactly that state.
     *
     * State the user has since set natively must never be regressed by a stale export:
     * a password that is no longer a bcrypt hash was re-hashed or replaced locally, and
     * an account with any native activity keeps its (possibly changed) email + verified flag.
     */
    public function applyAuth0Import(
        string $email,
        null|string $bcryptPasswordHash,
        bool $emailVerified,
        DateTimeImmutable $now,
    ): void {
        $this->legacyAuth0 = true;

        $hasNativeActivity = $this->lastLoginAt !== null
            || ($this->password !== null && !str_starts_with($this->password, '$2'));

        if (!$hasNativeActivity) {
            $this->email = self::canonicalizeEmail($email);

            if ($emailVerified && $this->emailVerifiedAt === null) {
                $this->emailVerifiedAt = $now;
            }
        }

        if (
            $bcryptPasswordHash !== null
            && ($this->password === null || str_starts_with($this->password, '$2'))
        ) {
            $this->password = $bcryptPasswordHash;
        }
    }

    public function changePassword(string $hashedPassword): void
    {
        $this->password = $hashedPassword;
    }

    /**
     * What the remember-me cookie is signed with next to the e-mail (config/packages/security.php): the password hash,
     * so a new password signs every device out, and the sign-out generation. Generation 0 answers exactly the password
     * - byte for byte what the cookies were signed with before the generation existed, so they stay valid at deploy.
     */
    public function getRememberMeSignatureSecret(): null|string
    {
        if ($this->rememberMeGeneration === 0) {
            return $this->password;
        }

        return ($this->password ?? '') . '#' . $this->rememberMeGeneration;
    }

    public function recordLogin(DateTimeImmutable $now): void
    {
        $this->lastLoginAt = $now;
    }

    public function markEmailVerified(DateTimeImmutable $now): void
    {
        if ($this->emailVerifiedAt === null) {
            $this->emailVerifiedAt = $now;
        }

        $this->emailConfirmationDue = false;
    }

    /**
     * A new account: its address is still to be confirmed. An address a sign-in provider confirmed is marked verified
     * instead (markEmailVerified())
     */
    public function expectEmailConfirmation(): void
    {
        $this->emailConfirmationDue = $this->emailVerifiedAt === null;
    }

    public function emailConfirmationSent(DateTimeImmutable $now): void
    {
        $this->emailConfirmationSentAt = $now;
    }

    public function changeEmail(string $email): void
    {
        $email = self::canonicalizeEmail($email);

        if ($email === $this->email) {
            return;
        }

        $this->email = $email;
        // The new address is unproven until its verification link is clicked
        $this->emailVerifiedAt = null;
        // What was sent went to the old address
        $this->emailConfirmationSentAt = null;
    }

    /**
     * The address it had before takes the account back. Confirmed: the link came to that mailbox
     */
    public function putEmailBack(string $email, DateTimeImmutable $now): void
    {
        $this->changeEmail($email);
        $this->markEmailVerified($now);
    }

    /**
     * Ends every open session. The remember-me cookies are a thing of their own (RevokeRememberMeCookies)
     */
    public function signOutEverywhere(): void
    {
        $this->sessionGeneration++;
    }

    public function getUserIdentifier(): string
    {
        assert($this->userId !== '');

        return $this->userId;
    }

    /**
     * @return non-empty-list<string>
     */
    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getPassword(): null|string
    {
        return $this->password;
    }
}
