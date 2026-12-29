<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * An account's address was replaced, and the address before it can still take it back
 * (docs/features/auth-hardening/email-change-notice.md). Same split token as ResetPasswordRequest.
 *
 * Several can be open for one account: a later change never ends an earlier undo, or whoever took the account over
 * would change the address twice.
 */
#[Entity]
#[Index(columns: ['previous_email'])]
class AccountEmailChange
{
    public const int UNDO_DAYS = 7;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public UserAccount $userAccount,
        // It was confirmed: an address nobody confirmed may be a stranger's and never gets a way into the account
        #[Immutable]
        #[Column(length: 320)]
        public string $previousEmail,
        #[Immutable]
        #[Column(unique: true)]
        public string $selector,
        #[Immutable]
        #[Column]
        public string $hashedVerifier,
        #[Immutable]
        #[Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $changedAt,
        #[Immutable]
        #[Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $undoableUntil,
    ) {
    }

    public function isOver(DateTimeImmutable $now): bool
    {
        return $this->undoableUntil <= $now;
    }

    /**
     * Whoever changed the address may have added ways of their own to sign in just before it, in the same sitting
     */
    public function suspectSince(): DateTimeImmutable
    {
        return $this->changedAt->modify('-1 day');
    }
}
