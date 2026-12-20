<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\DataImport;

use SpeedPuzzling\Web\Entity\DataImport;
use SpeedPuzzling\Web\Entity\DataImportSheet;
use SpeedPuzzling\Web\Query\GetImportSheetRows;
use SpeedPuzzling\Web\Repository\DataImportSheetRepository;
use SpeedPuzzling\Web\Value\DataImport\KnownExportLayout;

/**
 * Whether an import was read before we knew the export it is of (docs/features/data-import/layouts.md "Read before we
 * knew it"): a sheet that was read by guessing, whose header row is a known export's today. Such an import does not
 * stand for its file any more - bringing the same file again is worth reading, and it can be read again itself.
 */
readonly final class ImportReadBetterNow
{
    /** The header of an app's export is its first row - a few more, for a title somebody typed above it */
    private const int ROWS_LOOKED_AT = 5;

    public function __construct(
        private DataImportSheetRepository $sheets,
        private GetImportSheetRows $rows,
    ) {
    }

    /**
     * @return list<DataImportSheet> the sheets that would be read as a known export now
     */
    public function sheetsOf(DataImport $import): array
    {
        if ($import->cellsWipedAt !== null) {
            return [];
        }

        return array_values(array_filter($this->sheets->ofImport($import), $this->isBetterNow(...)));
    }

    /**
     * @return list<DataImportSheet> the sheets that are a known export and never got a mapping: the proposal failed,
     *         or is still on its way
     */
    public function neverSetUp(DataImport $import): array
    {
        if ($import->cellsWipedAt !== null || $import->isBeingSetUp() === false) {
            return [];
        }

        return array_values(array_filter(
            $this->sheets->ofImport($import),
            fn (DataImportSheet $sheet): bool => $sheet->mappingVersion === 0 && $this->isKnownExport($sheet),
        ));
    }

    private function isBetterNow(DataImportSheet $sheet): bool
    {
        return $sheet->mappingVersion !== 0 && ($sheet->mapping['layout'] ?? null) === null && $this->isKnownExport($sheet);
    }

    private function isKnownExport(DataImportSheet $sheet): bool
    {
        foreach ($this->rows->page($sheet->id->toString(), 0, self::ROWS_LOOKED_AT) as $row) {
            if (KnownExportLayout::matching(array_map(StoredCells::shown(...), $row['cells'])) !== null) {
                return true;
            }
        }

        return false;
    }
}
