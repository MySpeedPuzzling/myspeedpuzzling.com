<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where a barcode was looked up when it found no puzzle (docs/features/barcode-scanner/scan-misses.md) - the screen the
 * player was on, so the "Unknown barcodes" page can say which flows lose people.
 */
enum ScanSurface: string
{
    /** The add/edit time form's scanner (SearchPuzzleByEanController) */
    case TimeForm = 'time_form';
    /** "Report duplicate" on a puzzle page (SearchPuzzleByEanController) */
    case ReportDuplicate = 'report_duplicate';
    /** Multiscan's tray (MultiscanTray::scan()) - camera and typed codes */
    case Multiscan = 'multiscan';
    /** The header's search (GlobalSearch) - reported by the scanner itself (RecordScannedBarcodeController) */
    case GlobalSearch = 'global_search';
    /** The puzzle database's search field (PuzzleSearch) - reported by the scanner itself */
    case PuzzleSearch = 'puzzle_search';
    /** The site search overlay / page (site_search/_panel) - reported by the scanner itself */
    case SiteSearch = 'site_search';
    /** "Add puzzles" to what people bring to an event (event_collection/add) - reported by the scanner itself */
    case EventPuzzles = 'event_puzzles';
    /** "Add puzzles" to a collection shared with the player (shared_collection/add) - reported by the scanner itself */
    case SharedCollection = 'shared_collection';
    case Unknown = 'unknown';

    public static function fromInput(null|string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Unknown;
    }

    public function label(): string
    {
        return match ($this) {
            self::TimeForm => 'Add time',
            self::ReportDuplicate => 'Report duplicate',
            self::Multiscan => 'Multiscan',
            self::GlobalSearch => 'Header search',
            self::PuzzleSearch => 'Puzzle search',
            self::SiteSearch => 'Site search',
            self::EventPuzzles => 'Event puzzles',
            self::SharedCollection => 'Shared collection',
            self::Unknown => 'Unknown',
        };
    }
}
