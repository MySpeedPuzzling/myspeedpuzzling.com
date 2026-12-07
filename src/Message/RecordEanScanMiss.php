<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\ScanInput;
use SpeedPuzzling\Web\Value\ScanSurface;

/**
 * A signed-in player looked up a barcode that may have found no puzzle (docs/features/barcode-scanner/scan-misses.md).
 * The handler checks itself whether the code is a miss - the scanner on a search screen reports every code it reads.
 */
readonly final class RecordEanScanMiss implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        public string $ean,
        public ScanSurface $surface,
        public Platform $platform,
        public null|ScanInput $input = null,
    ) {
    }

    /**
     * Two lookups of one code at once (a double-tapped scan) must not both pass the "already recorded" check
     */
    public function lockKey(): string
    {
        return 'ean-scan-miss-' . strtolower($this->playerId) . '-' . preg_replace('/\D+/', '', $this->ean);
    }
}
