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
 * A room of the online venue's live video and its meeting at RealtimeKit (docs/features/online-competitions/venue.md
 * §2.2-2.3): the `hall` of an event day (everybody of the day's rounds), the `studio` of a round (its host, the guests
 * on air, the hidden viewers of the public watch page) - a table of the lounge comes with its branch. `scope` says which
 * one (LiveVideoScope), unique: the meeting is made on the first need (LiveVideoRooms) and kept.
 */
#[Entity]
#[UniqueConstraint(columns: ['scope'])]
class LiveVideoRoom
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        // Changes only with the round of a studio (roundMovedTo())
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        #[Immutable]
        #[Column(length: 120)]
        public string $scope,
        // hall | studio (LiveVideoScope::kind())
        #[Immutable]
        #[Column(length: 16)]
        public string $kind,
        // The RealtimeKit app the meeting is in (REALTIMEKIT_APP_ID when it was made): with another app configured the
        // room is made anew (LiveVideoRooms)
        #[Immutable]
        #[Column(length: 64)]
        public string $providerAppId,
        #[Immutable]
        #[Column(length: 64)]
        public string $providerMeetingId,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * A studio belongs to its round: when the round moves to another event, the studio goes with it - the deletion or the
     * end of the event it came from must not take its people out (MoveRoundToCompetitionHandler)
     */
    public function roundMovedTo(Competition $competition): void
    {
        $this->competition = $competition;
    }
}
