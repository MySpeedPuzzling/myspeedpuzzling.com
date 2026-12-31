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

/**
 * Somebody registered has changed what they answered to an organiser's own question: answered it later, otherwise, or took it back, or
 * gave their pair or team another name (registration.md "Own questions"). THAT they did, never the old or the new answer. Not written at
 * the registration itself, nor for what an organiser corrects. Only the event's organisers read it; it goes when the answers go.
 */
#[Entity]
#[UniqueConstraint(name: 'competition_registration_change_unique', columns: ['participant_id', 'question_id'])]
#[Index(name: 'competition_registration_change_by_question', columns: ['question_id', 'changed_at'])]
class CompetitionRegistrationChange
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne(inversedBy: 'ownAnswerChanges')]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipant $participant,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRegistrationQuestion $question,
        // The last time: several changes of one answer are one
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $changedAt,
    ) {
    }

    public function again(DateTimeImmutable $at): void
    {
        $this->changedAt = $at;
    }
}
