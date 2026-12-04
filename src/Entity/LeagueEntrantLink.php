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
use SpeedPuzzling\Web\Value\League\LeagueLinkKind;
use SpeedPuzzling\Web\Value\League\LeagueLinkVia;

/**
 * A participant of an event in the league said to be (`linked`) or never to be derived as (`refused`) a league team
 * (docs/features/leagues/README.md "Who is which team"). Unique per (league, participant, team); the handlers keep one
 * `linked` per participant per league DIVISION (a person may play for a team in each division). An explicit `linked` beats the derived matches (same ticket, same MSP player);
 * a `refused` vetoes them for that pair. `substitute` marks a stand-in who still counts for the team. On the league's
 * side, so nothing of the event is written; the participant's delete cascades it.
 */
#[Entity]
#[UniqueConstraint(name: 'league_entrant_link_unique', columns: ['league_id', 'participant_id', 'entrant_id'])]
class LeagueEntrantLink
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public League $league,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public LeagueEntrant $entrant,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipant $participant,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 16, enumType: LeagueLinkKind::class)]
        public LeagueLinkKind $kind,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 16, enumType: LeagueLinkVia::class)]
        public LeagueLinkVia $via,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => false])]
        public bool $substitute = false,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $createdByPlayer = null,
    ) {
    }

    /**
     * Linked again (a refused pair turned into a link, or the substitute mark changed) - as a fresh write.
     */
    public function relink(bool $substitute, LeagueLinkVia $via, DateTimeImmutable $now, null|Player $by): void
    {
        $this->kind = LeagueLinkKind::Linked;
        $this->substitute = $substitute;
        $this->via = $via;
        $this->createdAt = $now;
        $this->createdByPlayer = $by;
    }

    /**
     * MergeLeagueEntrants: the link moves with the team merged into another one.
     */
    public function mergedInto(LeagueEntrant $entrant): void
    {
        $this->entrant = $entrant;
    }

    public function refuse(LeagueLinkVia $via, DateTimeImmutable $now, null|Player $by): void
    {
        $this->kind = LeagueLinkKind::Refused;
        $this->substitute = false;
        $this->via = $via;
        $this->createdAt = $now;
        $this->createdByPlayer = $by;
    }
}
