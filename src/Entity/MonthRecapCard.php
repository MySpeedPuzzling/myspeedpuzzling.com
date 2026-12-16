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
 * What a player answered to the "Your December is ready" card of one month (docs/features/month-recap.md "The card"): hidden
 * by its ×, or done with because they shared or saved the recap. No row = not answered.
 */
#[Entity]
#[UniqueConstraint(columns: ['player_id', 'month'])]
class MonthRecapCard
{
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $hiddenAt = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $sharedAt = null;

    /** Set with the last of three cards hidden in a row: no card comes any more until the player asks for it in Statistics */
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $leftInPeaceAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        /** The first day of the month the card is about */
        #[Immutable]
        #[Column(type: Types::DATE_IMMUTABLE)]
        public DateTimeImmutable $month,
    ) {
    }

    public function hide(DateTimeImmutable $now): void
    {
        $this->hiddenAt ??= $now;
    }

    public function share(DateTimeImmutable $now): void
    {
        $this->sharedAt ??= $now;
    }

    public function isHidden(): bool
    {
        return $this->hiddenAt !== null && $this->sharedAt === null;
    }

    public function isAnswered(): bool
    {
        return $this->hiddenAt !== null || $this->sharedAt !== null;
    }

    public function leaveInPeace(DateTimeImmutable $now): void
    {
        $this->leftInPeaceAt ??= $now;
    }

    public function showAgain(): void
    {
        $this->hiddenAt = null;
        $this->leftInPeaceAt = null;
    }
}
