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
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\JoinInviteAnswer;

/**
 * A co-puzzler pick on the join link (docs/features/online-competitions/join-link.md D5, §3.4): somebody who joined
 * a pair/team round signed in picked a player for one member of their pair/team. The pick only asks - the member row
 * stays a plain name until the picked player accepts (answer()); declined and unanswered invites change nothing.
 */
#[Entity]
class CompetitionJoinInvite
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $answeredAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, nullable: true, enumType: JoinInviteAnswer::class)]
    public null|JoinInviteAnswer $answer = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        // The member row the picked player would become
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipantRound $participantRound,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $invitedPlayer,
        // The joiner who picked them - null once their account is gone
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $invitedByPlayer,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
    }

    public function answer(JoinInviteAnswer $answer, DateTimeImmutable $answeredAt): void
    {
        $this->answer = $answer;
        $this->answeredAt = $answeredAt;
    }

    public function isAnswered(): bool
    {
        return $this->answer !== null;
    }
}
