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
 * A raised hand in a lounge (docs/features/online-competitions/venue-parts.md §4 "Who may be heard"): somebody asked to
 * speak while 12 microphones were open or the hosts wanted hands, or raised it on purpose. In line by `raisedAt`; a host
 * lets them speak or lowers it, the person lowers it or opens the microphone themselves once a place is free. One per
 * person and lounge (`scope` = the day's hall). Written under LoungeLock only.
 */
#[Entity]
#[UniqueConstraint(name: 'online_raised_hand_scope_participant', columns: ['scope', 'participant_id'])]
class OnlineRaisedHand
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
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipant $participant,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $raisedAt,
    ) {
    }
}
