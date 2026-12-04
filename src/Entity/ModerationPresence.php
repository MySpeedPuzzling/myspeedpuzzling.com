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
use SpeedPuzzling\Web\Value\EscalationSubject;

/**
 * A reviewer has a review item open right now (docs/features/moderation-presence.md): the page sends a heartbeat every
 * minute while it is open and used, and removes the row when it is left. Others see "Anna has this open" on the item and
 * a badge in the queue while last_seen_at is recent (GetModerationPresence::ACTIVE_SECONDS) - so two moderators do not
 * work on one item unknowingly. Informs only: the decide handlers refuse the later decision anyway.
 *
 * One row per item and reviewer; a row the page could not remove (a closed laptop) goes stale and is deleted by the
 * reviewer's own next heartbeat a day later (RecordModerationPresenceHandler).
 */
#[Entity]
#[UniqueConstraint(columns: ['subject', 'subject_id', 'player_id'])]
class ModerationPresence
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(type: Types::STRING, length: 32, enumType: EscalationSubject::class)]
        public EscalationSubject $subject,
        #[Immutable]
        #[Column(type: UuidType::NAME)]
        public UuidInterface $subjectId,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $lastSeenAt,
    ) {
    }

    public function seen(DateTimeImmutable $at): void
    {
        $this->lastSeenAt = $at;
    }
}
