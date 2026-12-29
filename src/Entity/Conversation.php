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
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\ConversationStatus;

#[Entity]
#[UniqueConstraint(columns: ['initiator_id', 'recipient_id', 'sell_swap_list_item_id'])]
#[Index(columns: ['initiator_id'])]
#[Index(columns: ['recipient_id'])]
#[Index(columns: ['status'])]
#[Index(columns: ['last_message_at'])]
class Conversation
{
    #[Column(type: Types::STRING, length: 200, nullable: true)]
    public null|string $initiatorName = null;

    #[Column(type: Types::STRING, length: 200, nullable: true)]
    public null|string $recipientName = null;

    // The chat is about an offer of a whole box: copied from it, the chat outlives the offer. `puzzle` is the box's
    // first one. NULL = one puzzle, or no offer
    #[Immutable]
    #[Column(length: PuzzleBox::NAME_MAX_LENGTH, nullable: true)]
    public null|string $boxName;

    #[Immutable]
    #[Column(type: Types::SMALLINT, nullable: true)]
    public null|int $boxPuzzlesCount;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Player $initiator,
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Player $recipient,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, enumType: ConversationStatus::class)]
        public ConversationStatus $status,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|SellSwapListItem $sellSwapListItem = null,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Puzzle $puzzle = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $respondedAt = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $lastMessageAt = null,
    ) {
        $this->boxName = $sellSwapListItem?->boxName;
        $this->boxPuzzlesCount = $sellSwapListItem?->boxPuzzlesCount;
    }

    public function anonymizeInitiator(string $name): void
    {
        $this->initiatorName = $name;
        $this->initiator = null;
    }

    public function anonymizeRecipient(string $name): void
    {
        $this->recipientName = $name;
        $this->recipient = null;
    }

    public function accept(DateTimeImmutable $now): void
    {
        $this->status = ConversationStatus::Accepted;
        $this->respondedAt = $now;
    }

    public function ignore(DateTimeImmutable $now): void
    {
        $this->status = ConversationStatus::Ignored;
        $this->respondedAt = $now;
    }

    public function updateLastMessageAt(DateTimeImmutable $at): void
    {
        $this->lastMessageAt = $at;
    }

    /**
     * The listing this chat is about leaves the sell/swap list - the chat stays. The database sets the column NULL on
     * the delete; this does the same in memory, so a later flush in the same request (a nested dispatch flushes on its
     * own) never meets the deleted listing as a new entity.
     */
    public function listingLeft(): void
    {
        $this->sellSwapListItem = null;
    }
}
