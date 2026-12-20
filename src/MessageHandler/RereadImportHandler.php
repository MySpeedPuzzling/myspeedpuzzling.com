<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\DataImport;
use SpeedPuzzling\Web\Exceptions\DataImportNotFound;
use SpeedPuzzling\Web\Message\ReadImportFile;
use SpeedPuzzling\Web\Message\RereadImport;
use SpeedPuzzling\Web\Message\StartImportSheetOver;
use SpeedPuzzling\Web\Repository\DataImportRepository;
use SpeedPuzzling\Web\Repository\DataImportRowRepository;
use SpeedPuzzling\Web\Services\DataImport\ImportFileStorage;
use SpeedPuzzling\Web\Services\DataImport\ImportReadBetterNow;
use SpeedPuzzling\Web\Services\DataImport\ImportSlots;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Value\DataImport\RereadImportOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Two ways, by what the import made (docs/features/data-import/layouts.md "Read before we knew it"):
 *
 * - **nothing yet, or results only**: "Start over" for its sheets. The rows that wait or were left out are read as the
 *   export they are; a row that was added keeps what it was;
 * - **puzzles for the collection**: those rows can not say more any more - what they made is what Undo takes back. The
 *   same file is read as a new import instead, and "never twice" leaves the collection as it is: a solved puzzle that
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
        private ImportFileStorage $storage,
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

    private function asNewImport(DataImport $import): RereadImportOutcome
    {
        $bytes = $import->fileKey === null ? null : $this->storage->storedBytes($import->fileKey);

        if ($import->fileKey === null || $import->fileKind === null || $bytes === null) {
            return RereadImportOutcome::FileGone;
        }

        $id = Uuid::uuid7();
        $key = ImportFileStorage::objectKey($import->player->id->toString(), $id->toString(), $import->fileKind);
        $this->storage->copy($import->fileKey, $key);
        $again = DataImport::uploadOfFile($id, $import->player, $import->fileName, $import->fileKind, $bytes, $key, $this->clock->now());
        $again->uploadConfirmed($this->clock->now());
        $this->imports->save($again);
        $this->messageBus->dispatch(new ReadImportFile($id->toString()));

        return RereadImportOutcome::AsNewImport;
    }
}
