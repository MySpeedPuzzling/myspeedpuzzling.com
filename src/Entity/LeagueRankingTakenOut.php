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
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;

/**
 * Somebody whose brought points the organiser removed (docs/features/leagues/ranking.md "Import"): the next list with them in
 * it leaves them out again. `nameKey` = everybody of that name - of their country when the file says one (`country`, the one
 * country of the lines removed); null when another person here carries the name - then only the rows removed (`scopes`).
 * The preview names whoever is left out, with "Let them in".
 */
#[Entity]
class LeagueRankingTakenOut
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public League $league,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: LeagueRankingPerson::NAME_MAX_LENGTH)]
        public string $name,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: LeagueRankingSharedName::NAME_KEY_MAX_LENGTH, nullable: true)]
        public null|string $nameKey,
        #[Immutable]
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $scopes,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $takenOutAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 2, nullable: true)]
        public null|string $country = null,
    ) {
    }

    /**
     * The person's name was deleted for good (hidden-names.md "Deleting a name"): the lines taken out stay out by their
     * scopes
     */
    public function deleteName(string $deletedName, string $nameKey): void
    {
        $this->name = $deletedName;
        $this->nameKey = $nameKey;
        $this->country = null;
    }

    public function leavesOut(RankingImportedLine $line): bool
    {
        if (in_array($line->scope(), $this->scopes, true)) {
            return true;
        }

        // Somebody of that name from another country is somebody else
        return $this->nameKey === $line->nameKey && ($line->country === null || $this->country === null || $line->country === $this->country);
    }
}
