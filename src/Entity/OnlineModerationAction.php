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
use SpeedPuzzling\Web\Value\OnlineModerationActionType;

/**
 * One line of a lounge's moderation log - who did what when (docs/features/online-competitions/venue-parts.md §4
 * "Moderation", "What happened"): the host, the action and whom it was about. Written by every host action's handler;
 * pruned after 30 days with the chat (PruneOnlineMessages). The log's own page is "Built last".
 */
#[Entity]
#[Index(name: 'online_moderation_action_scope', columns: ['scope', 'happened_at'])]
#[Index(name: 'online_moderation_action_happened_at', columns: ['happened_at'])]
class OnlineModerationAction
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        #[Immutable]
        #[Column(length: 120)]
        public string $scope,
        #[Immutable]
        #[Column(length: 32, enumType: OnlineModerationActionType::class)]
        public OnlineModerationActionType $action,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $host,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|CompetitionParticipant $participant,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $happenedAt,
    ) {
    }
}
