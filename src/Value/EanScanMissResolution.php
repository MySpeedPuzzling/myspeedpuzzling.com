<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What came of a missed barcode, derived when read (GetEanScanMisses, docs/features/barcode-scanner/scan-misses.md):
 * the code is now on a puzzle, and who put it there.
 */
enum EanScanMissResolution: string
{
    /** A player who missed it linked it to a puzzle (an approved change request of theirs proposed it) */
    case LinkedByScanner = 'linked_by_scanner';
    /** A player who missed it added a new puzzle carrying it */
    case AddedByScanner = 'added_by_scanner';
    /** Somebody else put it on a puzzle (a proposal, a moderator, an import) */
    case ElsewhereLater = 'elsewhere_later';

    public function label(): string
    {
        return match ($this) {
            self::LinkedByScanner => 'Linked to a puzzle by the player who scanned it',
            self::AddedByScanner => 'Added as a new puzzle by the player who scanned it',
            self::ElsewhereLater => 'Put on a puzzle by somebody else',
        };
    }
}
