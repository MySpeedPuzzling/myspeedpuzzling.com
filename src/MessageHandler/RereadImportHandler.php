<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\DataImport;
use SpeedPuzzling\Web\Entity\DataImportSheet;
use SpeedPuzzling\Web\Exceptions\DataImportNotFound;
use SpeedPuzzling\Web\Message\ProposeImportMappings;
use SpeedPuzzling\Web\Message\RereadImport;
use SpeedPuzzling\Web\Message\StartImportSheetOver;
use SpeedPuzzling\Web\Repository\DataImportRepository;
use SpeedPuzzling\Web\Repository\DataImportRowRepository;
use SpeedPuzzling\Web\Repository\DataImportSheetRepository;
use SpeedPuzzling\Web\Services\DataImport\ImportFileStorage;
use SpeedPuzzling\Web\Services\DataImport\ImportReadBetterNow;
use SpeedPuzzling\Web\Services\DataImport\ImportSlots;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Value\DataImport\RereadImportOutcome;
use SpeedPuzzling\Web\Value\DataImportFileKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Two ways, by what the import made (docs/features/data-import/layouts.md "Read before we knew it"):
 *
 * - **nothing yet, or results only**: "Start over" for its sheets. The rows that wait or were left out are read as the
 *   export they are; a row that was added keeps what it was;
 * - **puzzles for the collection**: those rows can not say more any more - what they made is what Undo takes back. The
 *   same rows are read as a new import instead, and "never twice" leaves the collection as it is: a solved puzzle that
 *   is in it already gets its result only.
 */
#[AsMessageHandler]
readonly final class RereadImportHandler
{
    public function __construct(
        private DataImportRepository $imports,
        private DataImportRowRepository $rows,
        private ImportReadBetterNow $betterNow,
        private ImportSlots $slots,
        private DataImportSheetRepository $sheets,
        private EntityManagerInterface $entityManager,
        private IdLock $idLock,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws DataImportNotFound
     */
    public function __invoke(RereadImport $message): RereadImportOutcome
    {
        $import = Uuid::isValid($message->importId) ? $this->imports->find($message->importId) : null;

        if ($import === null) {
            throw new DataImportNotFound();
        }

        // Every start of an import counts the player's places under this lock
        $this->idLock->lockUntilCommit($import->player->id);

        if ($import->isBeingSetUp() === false && $import->canGoOn() === false) {
            return RereadImportOutcome::CanNotGoOn;
        }

        $sheets = $this->betterNow->sheetsOf($import);

        if ($sheets === []) {
            return RereadImportOutcome::NothingBetter;
        }

        // Read well already - asked for twice, or the player brought the file again themselves
        $good = $import->fileSha256 === null ? null : array_find(
            $this->imports->liveOfSameFile($import, $import->fileSha256),
            fn (DataImport $other): bool => $this->betterNow->sheetsOf($other) === [],
        );

        if ($good !== null) {
            $goodSheets = $this->sheets->ofImport($good);

            // Not one of its sheets was set up: the proposal failed, or is still on its way - asking again does no harm
            if ($goodSheets !== [] && array_all($goodSheets, static fn (DataImportSheet $sheet): bool => $sheet->mappingVersion === 0 && $sheet->setUpFailure === null)) {
                $this->messageBus->dispatch(new ProposeImportMappings($good->id->toString()));

                return RereadImportOutcome::AsNewImport;
            }

            return RereadImportOutcome::NothingBetter;
        }

        $asNew = $this->rows->hasAddedOwnedOnly($import);

        if (($asNew || $import->isFinished()) && $this->slots->isFullFor($import->player->id->toString())) {
            return RereadImportOutcome::NoFreePlace;
        }

        if ($asNew) {
            return $this->asNewImport($import);
        }

        if ($import->isFinished()) {
            $import->goOn($this->clock->now());
        }

        foreach ($sheets as $sheet) {
            $this->messageBus->dispatch(new StartImportSheetOver($import->id->toString(), $import->player->id->toString(), $sheet->id->toString(), $sheet->mappingVersion));
        }

        return RereadImportOutcome::InPlace;
    }

    /**
     * From the rows as they are stored, never from the file: that one is kept for a while only.
     */
    private function asNewImport(DataImport $import): RereadImportOutcome
    {
        $now = $this->clock->now();
        $id = Uuid::uuid7();
        $kind = $import->fileKind ?? DataImportFileKind::Csv;
        $again = DataImport::uploadOfFile($id, $import->player, $import->fileName, $kind, $import->fileSize ?? 0, ImportFileStorage::objectKey($import->player->id->toString(), $id->toString(), $kind), $now);
        $again->readFromRowsOf($import, $now);
        $this->imports->save($again);
        $copies = [];

        foreach ($this->sheets->ofImport($import) as $sheet) {
            $copies[] = [$sheet, $copy = $sheet->asReadFor(Uuid::uuid7(), $again)];
            $this->sheets->save($copy);
        }

        // The rows are copied by the database, which must know the new import and its sheets
        $this->entityManager->flush();

        foreach ($copies as [$sheet, $copy]) {
            $this->rows->copyAsRead($sheet, $copy);
        }

        $this->messageBus->dispatch(new ProposeImportMappings($id->toString()));

        return RereadImportOutcome::AsNewImport;
    }
}
