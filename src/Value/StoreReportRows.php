<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A store's report file as rows by column name. Both stores say their columns may move or grow, so a position is never
 * read; a missing column reads as ''.
 */
readonly final class StoreReportRows
{
    /**
     * @param list<array<string, string>> $rows lower-case column name => value
     */
    private function __construct(
        public array $rows,
    ) {
    }

    public static function parse(string $content, string $separator): self
    {
        // Google writes UTF-16 with a byte order mark
        $content = match (true) {
            str_starts_with($content, "\xFF\xFE") => (string) mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($content, "\xFE\xFF") => (string) mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16BE'),
            str_starts_with($content, "\xEF\xBB\xBF") => substr($content, 3),
            default => $content,
        };

        $header = null;
        $rows = [];

        foreach (preg_split('~\R~', $content) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            $cells = array_map(static fn (null|string $cell): string => trim((string) $cell), str_getcsv($line, $separator, '"', ''));

            if ($header === null) {
                $header = array_map(mb_strtolower(...), $cells);

                continue;
            }

            $row = [];

            foreach ($header as $index => $column) {
                $row[$column] = $cells[$index] ?? '';
            }

            $rows[] = $row;
        }

        return new self($rows);
    }

    /**
     * The sum of a column per day (and per value of another column), as statistics.
     *
     * @param null|callable(array<string, string>): bool $only
     * @return list<StoreStatistic>
     */
    public function sum(AppMetric $metric, ClientDevice $app, string $column, null|callable $only = null, null|string $segmentColumn = null): array
    {
        $sums = [];

        foreach ($this->rows as $row) {
            $day = $row['date'] ?? '';

            if (preg_match('~^\d{4}-\d{2}-\d{2}$~', $day) !== 1 || ($only !== null && !$only($row))) {
                continue;
            }

            $segment = $segmentColumn === null ? '' : mb_strtolower($row[$segmentColumn] ?? '');

            if ($segmentColumn !== null && $segment === '') {
                continue;
            }

            // "1,234" in some locales of the export
            $value = str_replace(',', '', $row[$column] ?? '');
            $sums[$day][$segment] = ($sums[$day][$segment] ?? 0) + (is_numeric($value) ? (int) $value : 0);
        }

        ksort($sums);
        $statistics = [];

        foreach ($sums as $day => $segments) {
            foreach ($segments as $segment => $value) {
                $statistics[] = new StoreStatistic($day, $metric, $app, $value, (string) $segment);
            }
        }

        return $statistics;
    }
}
