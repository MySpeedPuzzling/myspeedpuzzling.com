<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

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
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * Somebody who played a kept game: an account, or a typed name. Neither of them: nobody was written down for that side, or somebody
 * private left
 */
#[Entity]
#[UniqueConstraint(columns: ['game_id', 'player_id'])]
class PuzzleChessPlayer
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public PuzzleChessGame $game,
        #[Column(type: Types::SMALLINT)]
        #[Immutable]
        public int $side,
        #[Column(type: Types::SMALLINT)]
        #[Immutable]
        public int $position,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'SET NULL')]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public null|Player $player,
        #[Column(nullable: true)]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public null|string $guestName,
    ) {
    }

    /**
     * "Remove from my games", or their account is deleted. The others still read whom they played with, except of somebody private:
     * leaving would show a name that nobody saw before
     */
    public function leave(): void
    {
        if ($this->player === null) {
            return;
        }

        $this->guestName = $this->nameWithoutAccount();
        $this->player = null;
    }

    public function nameWithoutAccount(): null|string
    {
        if ($this->player === null) {
            return $this->guestName;
        }

        return $this->player->isPrivate ? null : PlayerDisplayName::of($this->player->name, $this->player->code);
    }

    /**
     * On a person's formal request (StoredNames)
     */
    public function deleteName(string $deletedName): void
    {
        $this->guestName = $deletedName;
    }
}
