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
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedFacts;

/**
 * One line of Home's feed log (docs/features/home-feed/phase-2-feed.md "Data"): append-only, written by Messenger
 * handlers listening to the domain events, with its facts worked out at that moment. Privacy is never stored here - it
 * is checked when the feed is read. A deleted result, listing, achievement or round takes its row along (FK cascade);
 * every row older than 90 days is pruned.
 *
 * The participants (`participant_ids`, a GIN index `custom_feed_event_participants`) and the actor's country are
 * copies, so the Following chip, "My country" and "Hide %name%" are WHERE conditions without a join.
 */
#[Entity]
#[Index(columns: ['occurred_at', 'id'])]
#[Index(columns: ['actor_id', 'occurred_at'])]
#[Index(columns: ['actor_country', 'occurred_at'])]
#[Index(columns: ['kind', 'occurred_at'])]
class FeedEvent
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $updatedAt = null;

    /**
     * @param list<string> $participantIds
     * @param array<string, int|bool> $facts
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(length: 30)]
        public FeedEventKind $kind,
        #[Immutable]
        #[Column(length: 80, unique: true)]
        public string $dedupeKey,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $occurredAt,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|Player $actor,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $participantIds,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 2, nullable: true)]
        public null|string $actorCountry,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: UuidType::NAME, nullable: true)]
        public null|UuidInterface $competitionId,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|PuzzleSolvingTime $solvingTime,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|SellSwapListItem $listing,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|CompetitionRound $competitionRound,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|int $piecesCount,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT, options: ['default' => 0])]
        public int $weight,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $facts,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * A result was edited: what it means is worked out again as of its original moment (RefreshResultInFeedHandler)
     *
     * @param list<string> $participantIds
     */
    public function refresh(
        FeedFacts $facts,
        int $weight,
        null|int $piecesCount,
        array $participantIds,
        null|string $actorCountry,
        null|UuidInterface $competitionId,
        DateTimeImmutable $now,
    ): void {
        $this->facts = $facts->toArray();
        $this->weight = $weight;
        $this->piecesCount = $piecesCount;
        $this->participantIds = $participantIds;
        $this->actorCountry = $actorCountry;
        $this->competitionId = $competitionId;
        $this->updatedAt = $now;
    }

    public function facts(): FeedFacts
    {
        return FeedFacts::fromArray($this->facts);
    }
}
