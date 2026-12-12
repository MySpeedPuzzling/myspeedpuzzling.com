<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * A pair's/team's synergy sums as of the pair/team model's fit (docs/features/puzzle-intelligence/README.md "Pair and
 * team predictions: the forward path"): its predictable results, their weight and weighted residual sum as of its last
 * one - the forward path fades them to now and shrinks them with the fit's κ (Group\GroupPredictionModel::predictRow()).
 * One row per model version that is shown forward. Written whole by the daily job in the fit's transaction
 * (Group\GroupForwardStateWriter, SQL); read by GetLineUpEstimateInputs. No foreign key, like the candidate model's
 * evidence: a removed pair/team's row goes with the next run.
 */
#[Entity]
class GroupPredictionTeamState
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: Types::SMALLINT)]
        public int $modelVersion,
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME)]
        public UuidInterface $teamId,
        #[Immutable]
        #[Column]
        public int $results,
        #[Immutable]
        #[Column]
        public float $weightSum,
        #[Immutable]
        #[Column]
        public float $residualSum,
        #[Immutable]
        #[Column]
        public DateTimeImmutable $lastSolvedAt,
    ) {
    }
}
