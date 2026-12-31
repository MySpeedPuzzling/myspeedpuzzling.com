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
use SpeedPuzzling\Web\Value\QuietNotice;

/**
 * What a player said about a quiet notice (docs/features/quiet-notices.md): one row per player and notice. No row = never
 * asked, the only time it is offered. The switch in the settings and the answer to the offer are this same row.
 */
#[Entity]
#[UniqueConstraint(columns: ['player_id', 'notice'])]
class QuietNoticeAnswer
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        #[Immutable]
        #[Column(length: 32)]
        public QuietNotice $notice,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public bool $isOn,
        // Only what happens after it is told
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $answeredAt,
    ) {
    }

    public function answer(bool $isOn, DateTimeImmutable $now): void
    {
        // The same answer again changes nothing: what is told goes on from the first yes
        if ($this->isOn !== $isOn) {
            $this->isOn = $isOn;
            $this->answeredAt = $now;
        }
    }
}
