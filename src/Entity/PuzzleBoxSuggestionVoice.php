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
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionSource;

/**
 * Who or what pointed to a PuzzleBoxSuggestion - "Suggested by 2 players", "The names say so". Once per source and player.
 */
#[Entity]
class PuzzleBoxSuggestionVoice
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        // Another one when two cards turn out to be about the same box
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public PuzzleBoxSuggestion $suggestion,
        #[Immutable]
        #[Column(type: Types::STRING, enumType: PuzzleBoxSuggestionSource::class)]
        public PuzzleBoxSuggestionSource $source,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $player,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $saidAt,
    ) {
    }

    public function moveTo(PuzzleBoxSuggestion $suggestion): void
    {
        $this->suggestion = $suggestion;
    }

    public function isFrom(PuzzleBoxSuggestionSource $source, null|Player $player): bool
    {
        return $this->source === $source && $this->player?->id->toString() === $player?->id->toString();
    }
}
