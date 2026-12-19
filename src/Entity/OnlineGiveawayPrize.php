<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * One prize of a giveaway (venue-parts.md §6 "Steps" 1): its name, how many of it there are (`pieces` - "3 × a puzzle
 * of the month") and its place in the list. `picturePath` is the optional picture (built last, docs/TODO.md) - null.
 */
#[Entity]
#[Index(name: 'online_giveaway_prize_giveaway', columns: ['giveaway_id'])]
class OnlineGiveawayPrize
{
    public const int LABEL_MAX_LENGTH = 100;
    public const int MAX_PIECES = 999;
    public const int MAX_PRIZES = 20;

    #[Column(nullable: true)]
    public null|string $picturePath = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public OnlineGiveaway $giveaway,
        #[Column(length: self::LABEL_MAX_LENGTH)]
        public string $label,
        #[Column]
        public int $pieces,
        #[Column]
        public int $position,
    ) {
    }

    public function change(string $label, int $pieces, int $position): void
    {
        $this->label = $label;
        $this->pieces = $pieces;
        $this->position = $position;
    }
}
