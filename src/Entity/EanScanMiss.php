<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\ScanInput;
use SpeedPuzzling\Web\Value\ScanSurface;

/**
 * A barcode a signed-in player looked up that found no puzzle (docs/features/barcode-scanner/scan-misses.md) - after the
 * misread correction, so a code corrected to a catalogue one is no miss. One row per player and code an hour
 * (RecordEanScanMissHandler); what came of it (linked, added as a new puzzle, nothing) is derived when read
 * (GetEanScanMisses), never stored.
 */
#[Entity]
#[Index(columns: ['player_id', 'ean', 'scanned_at'])]
#[Index(columns: ['ean'])]
#[Index(columns: ['scanned_at'])]
class EanScanMiss
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        /** Value\Ean::normalized() - digits without leading zeros, as the catalogue stores its codes */
        #[Immutable]
        #[Column(type: Types::STRING, length: 14)]
        public string $ean,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        #[Immutable]
        #[Column(type: Types::STRING, length: 32, enumType: ScanSurface::class)]
        public ScanSurface $surface,
        #[Immutable]
        #[Column(type: Types::STRING, length: 16, enumType: Platform::class)]
        public Platform $platform,
        #[Immutable]
        #[Column(type: Types::STRING, length: 16, nullable: true, enumType: ScanInput::class)]
        public null|ScanInput $input,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $scannedAt,
    ) {
    }
}
