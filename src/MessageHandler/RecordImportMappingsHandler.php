<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\DataImportSheet;
use SpeedPuzzling\Web\Exceptions\InvalidImportMapping;
use SpeedPuzzling\Web\Message\ParseImportSheet;
use SpeedPuzzling\Web\Message\RecordImportMappings;
use SpeedPuzzling\Web\Repository\DataImportRepository;
use SpeedPuzzling\Web\Repository\DataImportSheetRepository;
use SpeedPuzzling\Web\Repository\ImportLayoutRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Value\DataImport\ImportMapping;
use SpeedPuzzling\Web\Value\DataImport\ImportSheetOptions;
use SpeedPuzzling\Web\Value\DataImport\ImportSheetProposal;
use SpeedPuzzling\Web\Value\DataImport\MappedColumn;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Stores the import's proposals as version 1 of each sheet that has no mapping yet - under the import's lock, which
 * a discard takes too - and queues, in the same transaction, the parsing of every sheet that is data and needs no
 * question (for a sheet that is "not puzzles" the parse leaves its rows out). A sheet with a question waits for the
 * player; a sheet whose proposal can not be stored ends failed - the others are not held up by it.
 */
#[AsMessageHandler]
readonly final class RecordImportMappingsHandler
{
    public function __construct(
        private DataImportRepository $dataImportRepository,
        private DataImportSheetRepository $dataImportSheetRepository,
        private ImportLayoutRepository $importLayoutRepository,
        private MessageBusInterface $messageBus,
        private IdLock $idLock,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<string> the sheets whose parsing was queued
     */
    public function __invoke(RecordImportMappings $message): array
    {
        $this->idLock->lockUntilCommit(Uuid::fromString($message->importId));
        $import = $this->dataImportRepository->find($message->importId);

        if ($import === null || $import->isBeingSetUp() === false) {
            return [];
        }

        $queued = [];
        $applied = [];

        foreach ($this->dataImportSheetRepository->ofImport($import) as $sheet) {
            $stored = $message->proposals[$sheet->id->toString()] ?? null;

            if ($stored === null) {
                continue;
            }

            if ($sheet->mappingVersion !== 0 || $sheet->setUpFailure !== null) {
                continue;
            }

            try {
                $proposal = new ImportSheetProposal(
                    ImportMapping::fromArray($stored['mapping']),
                    ImportSheetOptions::fromArray($stored['options']),
                    $stored['valueAnswers'],
                    $stored['headerSignature'],
                );
            } catch (InvalidImportMapping $e) {
                // A proposal of ours that is no mapping is a bug of ours - for this sheet only: the sheet ends
                // failed, visibly, and is not proposed again and again; the other sheets go on
                $sheet->setUpFailed(DataImportSheet::SET_UP_MAPPING_INVALID);
                $this->logger->error('The mapping proposed for a sheet of an import can not be stored', [
                    'import_id' => $message->importId,
                    'sheet_id' => $sheet->id->toString(),
                    'exception' => $e,
                ]);

                continue;
            }

            $sheet->mappingProposed($proposal);

            // A known app changed its export: until we know the new one its players' files are only guessed at. It
            // went unseen for a month once (2026-11) - the names of the columns are in the sheet's first row
            if ($proposal->mapping->layout === null && preg_match('/puzzle[ _-]?tracker[ _-]?export/i', $import->fileName) === 1) {
                $this->logger->warning('An export of Puzzle Tracker was not recognised', [
                    'import_id' => $message->importId,
                    'sheet_id' => $sheet->id->toString(),
                ]);
            }

            // ... or added / renamed one column of it: the player is asked what it is, and it goes into
            // KnownExportLayout. Never its header here - it can be the player's own words, and it is in the sheet
            $unknown = $proposal->mapping->columnsNewInKnownExport();

            if ($unknown !== []) {
                $this->logger->warning('An export we know has a column we do not know', [
                    'import_id' => $message->importId,
                    'sheet_id' => $sheet->id->toString(),
                    'layout' => $proposal->mapping->layout,
                    'columns' => array_map(static fn (MappedColumn $column): int => $column->column, $unknown),
                ]);
            }

            if ($proposal->mapping->remembered !== null) {
                $applied[$proposal->mapping->remembered->id] = true;
            }

            // Also a sheet that is "not puzzles": its rows are left out by the same job as after a confirmed mapping.
            // And a sheet with a question: only the rows the question decides wait (PendingQuestionRows)
            $this->messageBus->dispatch(new ParseImportSheet($message->importId, $sheet->id->toString(), $sheet->mappingVersion));
            $queued[] = $sheet->id->toString();
        }

        // A remembered layout was used: once per import, however many of its sheets it fitted
        foreach (array_keys($applied) as $layoutId) {
            $layout = $this->importLayoutRepository->find($layoutId);

            if ($layout !== null && $layout->isOwnedBy($import->player->id->toString())) {
                $layout->applied($this->clock->now());
            }
        }

        $import->workedOn($this->clock->now());

        return $queued;
    }
}
