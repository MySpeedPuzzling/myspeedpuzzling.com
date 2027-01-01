<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\GuestLinkAskedBy;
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
 * "This guest is that player": a guest (a name without an account) in the pairs/teams of `requester` is the
 * registered player `target`. Either side may start it (`askedBy`, docs/features/pairs-and-teams/guest-claims.md):
 *
 * - the member ("They have an account now") - the player answers;
 * - the player themselves ("Find results with you") - the member answers, because the results are theirs.
 *
 * Nothing changes until whoever was asked agrees - accepting puts those results into the player's own history.
 * `requester` is always the member whose pairs/teams hold the guest, whoever asked.
 */
#[Entity]
#[Index(columns: ['requester_id', 'guest_key'])]
class GuestLinkRequest
{
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $resolvedAt = null;

    // null = waiting for an answer
    #[Column(nullable: true)]
    public null|bool $accepted = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $requester,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $target,
        // Member key of the guest ("g:" + normalised name) in the requester's pairs/teams
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING)]
        public string $guestKey,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING)]
        public string $guestName,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $requestedAt,
        #[Immutable]
        #[Column(type: Types::STRING, length: 10, enumType: GuestLinkAskedBy::class, options: ['default' => 'member'])]
        public GuestLinkAskedBy $askedBy = GuestLinkAskedBy::Member,
    ) {
    }

    /**
     * Who may answer: whoever did not ask.
     */
    public function answerer(): Player
    {
        return $this->askedBy === GuestLinkAskedBy::Guest ? $this->requester : $this->target;
    }

    /**
     * Who is told about a yes: whoever asked.
     */
    public function asker(): Player
    {
        return $this->askedBy === GuestLinkAskedBy::Guest ? $this->target : $this->requester;
    }

    public function isPending(): bool
    {
        return $this->resolvedAt === null;
    }

    /**
     * The guest's name was deleted for good (hidden-names.md "Deleting a name") - the request follows the pair or team
     */
    public function deleteName(string $deletedName, string $guestKey): void
    {
        $this->guestName = $deletedName;
        $this->guestKey = $guestKey;
    }

    public function resolve(bool $accepted, DateTimeImmutable $at): void
    {
        $this->accepted = $accepted;
        $this->resolvedAt = $at;
    }
}
