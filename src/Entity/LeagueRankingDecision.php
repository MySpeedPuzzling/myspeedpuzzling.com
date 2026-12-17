<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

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
 * An answer of the organiser to "Who is who?" of a ranking (docs/features/leagues/ranking.md), kept so that it holds
 * when a round is counted again, its results are published again or a file is imported again. `scope` =
 * RankingEvidence::$scope (one participant of one event, one row of a file), or RankingWhoIsWho::nameScope() = the name in
 * every event to come.
 */
#[Entity]
#[UniqueConstraint(name: 'league_ranking_decision_unique', columns: ['league_id', 'scope'])]
class LeagueRankingDecision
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
        #[Immutable]
        #[Column(length: 80)]
        public string $scope,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public LeagueRankingPerson $person,
    ) {
    }

    public function meansNow(LeagueRankingPerson $person): void
    {
        $this->person = $person;
    }
}
