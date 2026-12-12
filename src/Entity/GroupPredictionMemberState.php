<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * A player's offset sums over their pairs/teams as of the pair/team model's fit - what a pair's/team's synergy is shrunk
 * toward (docs/features/puzzle-intelligence/README.md "Pair and team predictions: the forward path"): results and
 * residual sum over all their pairs/teams, then over the ones whose every member was known. Sums, not the offset: the
 * forward path applies the fit's member κ (Group\GroupPredictionModel::memberPrior()). Written whole by the daily job
 * (Group\GroupForwardStateWriter); no foreign key - a removed player's row goes with the next run.
 */
#[Entity]
class GroupPredictionMemberState
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: Types::SMALLINT)]
        public int $modelVersion,
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME)]
        public UuidInterface $playerId,
        #[Immutable]
        #[Column]
        public int $results,
        #[Immutable]
        #[Column]
        public float $residualSum,
        #[Immutable]
        #[Column]
        public int $knownResults,
        #[Immutable]
        #[Column]
        public float $knownResidualSum,
    ) {
    }
}
