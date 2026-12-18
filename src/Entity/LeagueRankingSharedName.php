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
 * A name two people of a ranking carry (RankingWhoIsWho): nothing is added to either by the name alone. `nameKey` =
 * ParticipantNameKey::of().
 */
#[Entity]
#[UniqueConstraint(name: 'league_ranking_shared_name_unique', columns: ['league_id', 'name_key'])]
class LeagueRankingSharedName
{
    public const int NAME_KEY_MAX_LENGTH = 255;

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
        #[Column(length: self::NAME_KEY_MAX_LENGTH)]
        public string $nameKey,
    ) {
    }
}
