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
use SpeedPuzzling\Web\Value\EscalationSubject;

/**
 * A moderator was not sure and passed a review to the team ("Not sure", docs/features/moderation-escalation.md).
 * While it is open, only an admin decides the item - moderators still see it, marked "With the team".
 *
 * Open = not returned. Nothing closes it when the item is decided: the item no longer waits, which is what every
 * reader checks (GetModerationEscalations) - so a decision, an outdated request, a merge or a deleted puzzle all end
 * it without a write. An admin may hand it back to the moderators instead, with a note ("Back to moderators").
 * Rows are kept - the history of what was passed on, by whom, and what came of it.
 */
#[Entity]
#[Index(columns: ['subject', 'subject_id'])]
class ModerationEscalation
{
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $returnedAt = null;

    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $returnedBy = null;

    // Why the team handed it back - what the moderators read on the item
    #[Column(type: Types::TEXT, nullable: true)]
    public null|string $returnNote = null;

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
        // Kept as null when the moderator's player is deleted
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $escalatedBy,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $escalatedAt,
        // What made it unclear (optional)
        #[Immutable]
        #[Column(type: Types::TEXT, nullable: true)]
        public null|string $note,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->returnedAt === null;
    }

    public function returnToModerators(Player $admin, string $note, DateTimeImmutable $at): void
    {
        $this->returnedAt = $at;
        $this->returnedBy = $admin;
        $this->returnNote = $note;
    }
}
