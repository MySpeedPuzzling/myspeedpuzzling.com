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
use SpeedPuzzling\Web\Value\ResultCommentDeletedBy;
use SpeedPuzzling\Web\Value\ResultCommentText;

/**
 * Another player's words on a result - the result is the post (docs/features/home-feed/phase-4-comments.md "Data"). One
 * level deep: `parent` is always a top-level comment of the same result (null = top level). Every delete is soft: hidden
 * at once, the text kept 30 days for moderation only, then erased by the daily prune (a row without live replies is
 * removed, one with replies stays as an empty tombstone). Cascades with the result and the author (account deletion);
 * replies of a deleted account's comment become top level (SET NULL). Not the owner's own caption
 * (`puzzle_solving_time.comment`).
 */
#[Entity]
#[Index(name: 'result_comment_time_created', columns: ['solving_time_id', 'created_at'])]
#[Index(name: 'result_comment_player_created', columns: ['player_id', 'created_at'])]
class ResultComment
{
    public const int EDIT_WINDOW_MINUTES = 15;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|DateTimeImmutable $editedAt = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|DateTimeImmutable $deletedAt = null;

    #[Column(length: 10, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|ResultCommentDeletedBy $deletedBy = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(name: 'solving_time_id', nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public PuzzleSolvingTime $solvingTime,
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public Player $player,
        #[Column(type: Types::TEXT)]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public string $content,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        #[Immutable]
        public DateTimeImmutable $createdAt,
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        #[Immutable]
        public null|ResultComment $parent = null,
        // The reply this one answers when it answers a reply (shown as "Simonka ▸ Anna" at read time, never stored as
        // a name - a private or blocked author stays behind the read rules). Null for a comment or a reply to the
        // top-level comment itself
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        #[Immutable]
        public null|ResultComment $replyTo = null,
    ) {
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }

    public function isEditableAt(DateTimeImmutable $now): bool
    {
        return $this->deletedAt === null
            && $now < $this->createdAt->modify('+' . self::EDIT_WINDOW_MINUTES . ' minutes');
    }

    public function edit(ResultCommentText $text, DateTimeImmutable $now): void
    {
        if ($text->value === $this->content) {
            return;
        }

        $this->content = $text->value;
        $this->editedAt = $now;
    }

    public function delete(ResultCommentDeletedBy $by, DateTimeImmutable $now): void
    {
        if ($this->deletedAt !== null) {
            return;
        }

        $this->deletedAt = $now;
        $this->deletedBy = $by;
    }

    public function isWrittenBy(string $playerId): bool
    {
        return $this->player->id->toString() === strtolower($playerId);
    }
}
