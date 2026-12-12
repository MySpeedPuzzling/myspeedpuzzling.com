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
 * H3 of the pair/team model, "splits well" (docs/features/pair-team-predictions/README.md): a puzzle's weight and sum of
 * its non-event pair/team residuals net of synergy and offsets, as of its last update - stored only while the part is on
 * in the shown version's fit (Group\GroupPredictionModel::KILLED_PARTS), so switching it on is one constant: the next
 * daily run writes these rows and the forward path reads them (Group\GroupPredictionModel::puzzleOffsetOf()). Written
 * whole by Group\GroupForwardStateWriter; no foreign key - a merged puzzle's row goes with the next run.
 */
#[Entity]
class GroupPredictionPuzzleState
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: Types::SMALLINT)]
        public int $modelVersion,
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME)]
        public UuidInterface $puzzleId,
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
