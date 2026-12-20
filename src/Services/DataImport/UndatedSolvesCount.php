<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\DataImport;

use SpeedPuzzling\Web\Value\DataImport\ImportField;
use SpeedPuzzling\Web\Value\DataImport\ImportMapping;
use SpeedPuzzling\Web\Value\DataImport\ImportQuestion;
use SpeedPuzzling\Web\Value\DataImport\ImportQuestionType;
use SpeedPuzzling\Web\Value\DataImport\ImportSheetOptions;
use SpeedPuzzling\Web\Value\DataImport\ImportText;
use SpeedPuzzling\Web\Value\DataImport\ImportWordMeaning;
use SpeedPuzzling\Web\Value\DataImport\KnownExportLayout;
use SpeedPuzzling\Web\Value\DataImport\MappedColumn;

/**
 * Counts the rows a known app calls solved that say no day, while the sheet's rows stream past for its times and
 * dates (ImportColumnDecisions - one read of them) - and asks the one question about them
 * (ImportQuestionType::UndatedSolves, docs/features/data-import/columns.md "Solved, but when?").
 */
final class UndatedSolvesCount
{
    private int $rows = 0;
    private bool $started = false;
    private readonly null|KnownExportLayout $layout;
    private readonly null|MappedColumn $status;
    private readonly null|MappedColumn $date;

    public function __construct(
        private readonly ImportMapping $mapping,
    ) {
        $this->layout = $mapping->layout === null || $mapping->isImported() === false ? null : KnownExportLayout::byId($mapping->layout);
        $this->status = $mapping->column(ImportField::Status);
        $this->date = $mapping->column(ImportField::SolvedOn);
    }

    /**
     * @param iterable<int, array<int, array<string, mixed>>> $rows
     *
     * @return \Generator<int, array<int, array<string, mixed>>> the same rows, counted as they are read
     */
    public function counting(iterable $rows): \Generator
    {
        $this->started = true;
        $table = $this->mapping->table();

        foreach ($rows as $number => $cells) {
            if ($table !== null && $table->holdsRow($number) && $this->isUndatedSolve($cells)) {
                $this->rows++;
            }

            yield $number => $cells;
        }
    }

    /**
     * A sheet without a time and a date column is not read for its times and dates at all: then it is read here.
     *
     * @param iterable<int, array<int, array<string, mixed>>> $rows
     */
    public function countUnread(iterable $rows): void
    {
        if ($this->started || $this->layout === null || $this->layout->statusWords === [] || $this->status === null) {
            return;
        }

        // Read to the end, only to be counted
        iterator_count($this->counting($rows));
    }

    public function question(ImportSheetOptions $options): null|ImportQuestion
    {
        if ($this->rows === 0 || $this->status === null || $options->undated !== null) {
            return null;
        }

        return new ImportQuestion(
            ImportQuestionType::UndatedSolves,
            $this->date->column ?? $this->status->column,
            [ImportQuestion::COLLECTION_ONLY],
            rows: $this->rows,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $cells
     */
    private function isUndatedSolve(array $cells): bool
    {
        if ($this->layout === null || $this->status === null || ($this->date !== null && StoredCells::isBlank($cells[$this->date->column] ?? null) === false)) {
            return false;
        }

        $word = ImportText::plain(ImportText::clean(StoredCells::shown($this->layout->cells($cells)[$this->status->column] ?? null)));
        $meaning = $this->layout->statusWords[$word] ?? null;

        return $meaning === ImportWordMeaning::Both || $meaning === ImportWordMeaning::Result;
    }
}
