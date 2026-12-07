<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\EanScanMissResolution;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\ScanSurface;

/**
 * One missed barcode on the "Unknown barcodes" page (GetEanScanMisses): every miss of the code taken together.
 */
readonly final class EanScanMissGroup
{
    /**
     * @param list<ScanSurface> $surfaces
     * @param list<Platform> $platforms
     * @param list<string> $brands the brands whose EAN prefix the code starts with (the longest one that matches)
     */
    public function __construct(
        public string $ean,
        public int $scans,
        public int $players,
        public DateTimeImmutable $firstSeenAt,
        public DateTimeImmutable $lastSeenAt,
        public array $surfaces,
        public array $platforms,
        public array $brands,
        public bool $proposalPending,
        public null|EanScanMissResolution $resolution = null,
        public null|string $puzzleId = null,
        public null|string $puzzleName = null,
    ) {
    }
}
