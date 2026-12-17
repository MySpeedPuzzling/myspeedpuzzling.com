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

/**
 * A file of points brought into a ranking (docs/features/leagues/ranking.md "Import") - importing it again replaces its
 * own lines and nothing else. Only its name is kept, never the file.
 */
#[Entity]
class LeagueRankingImport
{
    public const int FILE_NAME_MAX_LENGTH = 200;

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
        #[Column(length: self::FILE_NAME_MAX_LENGTH)]
        public string $fileName,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $importedAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $importedByPlayer = null,
    ) {
        $this->fileName = mb_substr($fileName, 0, self::FILE_NAME_MAX_LENGTH);
    }

    public function importedAgain(string $fileName, DateTimeImmutable $now, null|Player $by): void
    {
        $this->fileName = mb_substr($fileName, 0, self::FILE_NAME_MAX_LENGTH);
        $this->importedAt = $now;
        $this->importedByPlayer = $by;
    }
}
