<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * How far one participant of a result's thread has read it (docs/features/home-feed/phase-4-comments.md "Unread mark"):
 * the comments the player is shown, written by others after `readAt`, are "N new" on the comments entry. Set when the
 * thread was in view on the result detail (the beacon) and when the player writes a comment; only ever forward.
 * Cascades with the player and the result. The unique key (player first) is what the summaries' join reads.
 */
#[Entity]
#[UniqueConstraint(name: 'result_comment_read_unique', columns: ['player_id', 'solving_time_id'])]
class ResultCommentRead
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public Player $player,
        #[ManyToOne]
        #[JoinColumn(name: 'solving_time_id', nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public PuzzleSolvingTime $solvingTime,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public DateTimeImmutable $readAt,
    ) {
    }

    /**
     * Read up to `$moment` - never backwards (a late beacon of an older page)
     */
    public function readUpTo(DateTimeImmutable $moment): void
    {
        if ($moment > $this->readAt) {
            $this->readAt = $moment;
        }
    }
}
