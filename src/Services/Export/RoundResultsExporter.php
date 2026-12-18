<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Export;

use DateTimeZone;
use LogicException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use SpeedPuzzling\Web\Results\Export\ExportFile;
use SpeedPuzzling\Web\Results\RoundResultEntry;
use SpeedPuzzling\Web\Results\RoundPuzzleFormatView;
use SpeedPuzzling\Web\Results\RoundPuzzleSlot;
use SpeedPuzzling\Web\Results\RoundResultEntryMember;
use SpeedPuzzling\Web\Value\ExportFormat;
use Symfony\Contracts\Translation\TranslatorInterface;
use SpeedPuzzling\Web\Value\TableLabels;

/**
 * One round's official results as a spreadsheet for the organiser (results desk "Export"): one row per entry in
 * ranking order - also did not start and no result yet - with rank, table, entrant, members, country, the result
 * as the pages show it plus its raw number, qualified, and who entered the result when.
 *
 * One table, so CSV is a single file (not the data export's ZIP of sections) and XLSX a single sheet. Every cell
 * goes through SpreadsheetSafeValue: entrants' names are typed by people, and a spreadsheet must never run them as
 * formulas. Headers and values are in the organiser's language; times are h:mm:ss, dates in the round's zone.
 *
 * A `pick` round (competition toolkit A4) adds, per position in solving order 1..K, the puzzle (its label, the name only
 * once it is out - the public rule of RoundPuzzlesVisibleNow), the time it was finished at, its own time and the pieces
 * placed on it. Every other round exports exactly the columns it always did.
 *
 * A round that uses divisions (shared-puzzles-and-divisions.md D2) adds "Division" and "Division rank" right after
 * "Rank" (the short label is for the screen - the export names the division in full).
 *
 * A round with table labels (table-labels-and-plates.md) writes the label in "Table" and the number in "Table number"
 * right after it.
 */
readonly final class RoundResultsExporter
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param list<RoundResultEntry> $entries in ranking order (GetRoundResultEntries::forRound())
     * @param null|RoundPuzzleFormatView $pickFormat the round's format when it is a `pick` round
     * @param bool $withDivisions the round uses divisions
     * @param null|TableLabels $tableLabels the round's table labels
     * @param bool $pairs a pair round - "Who played" in the pair's words
     */
    public function export(array $entries, null|int $piecesCount, string $timezone, ExportFormat $format, null|RoundPuzzleFormatView $pickFormat = null, bool $withDivisions = false, null|TableLabels $tableLabels = null, bool $pairs = false): ExportFile
    {
        // Finished with pieces missing (competition toolkit T6): a last column only when some entry has them - every other
        // round exports exactly the columns it did
        $withMissing = array_any($entries, static fn (RoundResultEntry $entry): bool => $entry->missingPieces !== null);
        $missingHeader = $withMissing ? [$this->translator->trans('finished_missing.export_column')] : [];
        // Who played (official-results.md "Who played"): a last column only when some pair/team has it
        $withLineUp = array_any($entries, static fn (RoundResultEntry $entry): bool => $entry->lineUp !== null);
        $lineUpHeader = $withLineUp ? [$this->translator->trans('line_up.export_column')] : [];
        $rows = [[...$this->header($withDivisions, $tableLabels !== null), ...$this->puzzlesHeader($pickFormat), ...$missingHeader, ...$lineUpHeader]];

        foreach ($entries as $entry) {
            $rows[] = [
                ...$this->row($entry, $piecesCount, new DateTimeZone($timezone), $withDivisions, $tableLabels),
                ...$this->puzzlesRow($entry, $pickFormat),
                ...($withMissing ? [$entry->missingPieces] : []),
                ...($withLineUp ? [$entry->lineUp !== null ? $this->translator->trans('line_up.' . ($pairs ? 'pair' : 'team') . '.' . $entry->lineUp->value) : null] : []),
            ];
        }

        return match ($format) {
            ExportFormat::Csv => new ExportFile($this->csv($rows), 'text/csv; charset=UTF-8', 'csv'),
            ExportFormat::Xlsx => new ExportFile($this->xlsx($rows), $format->contentType(), 'xlsx'),
            default => throw new LogicException('Round results export only as CSV or XLSX.'),
        };
    }

    /**
     * @return list<string>
     */
    private function header(bool $withDivisions, bool $withTableLabels = false): array
    {
        return array_map(
            fn (string $column): string => $this->translator->trans('results_desk.export.column.' . $column),
            ['rank', ...($withDivisions ? ['division', 'division_rank'] : []), 'table', ...($withTableLabels ? ['table_number'] : []), 'entrant', 'members', 'country', 'result', 'seconds', 'pieces_placed', 'qualified', 'entered_by', 'entered_at'],
        );
    }

    /**
     * @return list<null|int|string>
     */
    private function row(RoundResultEntry $entry, null|int $piecesCount, DateTimeZone $zone, bool $withDivisions, null|TableLabels $tableLabels = null): array
    {
        return [
            $entry->rank,
            ...($withDivisions ? [$entry->division?->name, $entry->divisionRank] : []),
            ...($tableLabels !== null ? [TableLabels::display($tableLabels, $entry->tableNumber), $entry->tableNumber] : [$entry->tableNumber]),
            $entry->displayName(),
            implode(', ', array_map(static fn (RoundResultEntryMember $member): string => $member->name, $entry->members)),
            implode(', ', array_map(strtoupper(...), $entry->countries)),
            $this->resultText($entry, $piecesCount),
            $entry->result->seconds,
            $entry->result->piecesPlaced,
            $entry->isQualified() ? $this->translator->trans('results_desk.export.yes') : null,
            // Recorded by the puzzler's own tap through online timing - nobody at the desk entered it
            $entry->resultEnteredAutomatically ? $this->translator->trans('official_results.entered_automatically') : $entry->resultEnteredByName,
            $entry->resultEnteredAt?->setTimezone($zone)->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @return list<string>
     */
    private function puzzlesHeader(null|RoundPuzzleFormatView $pickFormat): array
    {
        if ($pickFormat === null) {
            return [];
        }

        $columns = [];

        for ($position = 1; $position <= $this->positions($pickFormat); $position++) {
            foreach (['export_puzzle', 'export_finished_at', 'export_time', 'export_pieces'] as $column) {
                $columns[] = $this->translator->trans('competition_toolkit.desk_puzzles.' . $column, ['%position%' => $position]);
            }
        }

        return $columns;
    }

    /**
     * @return list<null|int|string>
     */
    private function puzzlesRow(RoundResultEntry $entry, null|RoundPuzzleFormatView $pickFormat): array
    {
        if ($pickFormat === null) {
            return [];
        }

        /** @var array<string, RoundPuzzleSlot> $slots */
        $slots = [];
        foreach ($pickFormat->slots as $slot) {
            $slots[strtolower($slot->roundPuzzleId)] = $slot;
        }

        $items = $entry->puzzles !== null ? $entry->puzzles->items : [];
        $cells = [];

        for ($index = 0; $index < $this->positions($pickFormat); $index++) {
            $item = $items[$index] ?? null;

            if ($item === null) {
                array_push($cells, null, null, null, null);

                continue;
            }

            $slot = $slots[strtolower($item->roundPuzzleId)] ?? null;
            $duration = $entry->puzzles?->duration($index);

            $cells[] = $slot === null ? '?' : ($slot->puzzle !== null ? $slot->label . ' - ' . $slot->puzzle->puzzleName : $slot->label);
            $cells[] = $item->done && $item->atSeconds !== null ? self::time($item->atSeconds) : null;
            $cells[] = $item->done && $duration !== null ? self::time($duration) : null;
            $cells[] = $item->done ? null : $item->piecesPlaced;
        }

        return $cells;
    }

    /**
     * One group of columns per puzzle an entrant solves (K) - a record never holds more (too_many_puzzles).
     */
    private function positions(RoundPuzzleFormatView $pickFormat): int
    {
        return max(1, $pickFormat->toSolve);
    }

    private static function time(int $seconds): string
    {
        return sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    private function resultText(RoundResultEntry $entry, null|int $piecesCount): null|string
    {
        $result = $entry->result;

        if ($result->seconds !== null) {
            return sprintf('%d:%02d:%02d', intdiv($result->seconds, 3600), intdiv($result->seconds % 3600, 60), $result->seconds % 60);
        }

        if ($result->piecesPlaced !== null) {
            return $piecesCount !== null
                ? $this->translator->trans('official_results.result.pieces_placed_of', ['%placed%' => $result->piecesPlaced, '%pieces%' => $piecesCount])
                : $this->translator->trans('official_results.result.pieces_placed', ['%placed%' => $result->piecesPlaced]);
        }

        if ($result->didNotStart) {
            return $this->translator->trans('official_results.result.did_not_start');
        }

        return null;
    }

    /**
     * @param list<list<null|int|string>> $rows
     */
    private function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        assert($handle !== false);

        // A BOM, so a spreadsheet opened by double click reads names with accents as UTF-8
        fwrite($handle, "\xEF\xBB\xBF");

        foreach ($rows as $row) {
            fputcsv($handle, array_map(SpreadsheetSafeValue::forCsv(...), $row), ',', '"', '');
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content !== false ? $content : '';
    }

    /**
     * The sheet's name in the organiser's language - without the characters a sheet name may not have, at most 31 long.
     */
    public static function sheetTitle(string $title): string
    {
        $title = trim((string) preg_replace('~[:\\\\/?*\[\]]~u', ' ', $title));
        $title = mb_substr($title, 0, 31);

        return $title !== '' ? $title : 'Results';
    }

    /**
     * @param list<list<null|int|string>> $rows
     */
    private function xlsx(array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(self::sheetTitle($this->translator->trans('results_desk.export.sheet')));

        foreach ($rows as $rowIndex => $values) {
            foreach ($values as $columnIndex => $value) {
                if ($rowIndex === 0) {
                    $sheet->setCellValueExplicit([$columnIndex + 1, 1], (string) $value, DataType::TYPE_STRING);

                    continue;
                }

                SpreadsheetSafeValue::writeXlsxCell($sheet, $columnIndex + 1, $rowIndex + 1, $value);
            }
        }

        $columns = count($rows[0] ?? []);
        $sheet->getStyle([1, 1, max(1, $columns), 1])->getFont()->setBold(true);
        $sheet->freezePane('A2');

        for ($column = 1; $column <= $columns; $column++) {
            $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'round_results_');
        assert(is_string($tempFile));

        try {
            new Xlsx($spreadsheet)->save($tempFile);
            $content = file_get_contents($tempFile);
        } finally {
            unlink($tempFile);
        }

        return $content !== false ? $content : '';
    }
}
