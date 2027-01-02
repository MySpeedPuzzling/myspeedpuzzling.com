<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Message\MarkImportedResultUnboxed;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Message\RecalculateXpChainForSolve;
use SpeedPuzzling\Web\Repository\DataImportRowRepository;
use SpeedPuzzling\Web\Repository\PuzzleRedirectRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\UnlistedPuzzleRepository;
use SpeedPuzzling\Web\Services\DataImport\ImportRowAdder;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupShownPredictions;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupShownPredictor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\SolvingTimePredictor;
use SpeedPuzzling\Web\Value\DataImport\MarkUnboxedOutcome;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Not EditPuzzleSolvingTime: that is the player's own edit - it tells everybody else of a pair/team who edited the
 * result and looks for its event again. Here only the lost fact is added and nobody is told; predictions, XP and
 * achievements follow as after an edit.
 */
#[AsMessageHandler]
readonly final class MarkImportedResultUnboxedHandler
{
    public function __construct(
        private PuzzleSolvingTimeRepository $solvingTimeRepository,
        private DataImportRowRepository $rowRepository,
        private UnlistedPuzzleRepository $unlistedPuzzleRepository,
        private PuzzleRedirectRepository $puzzleRedirectRepository,
        private SolvingTimePredictor $solvingTimePredictor,
        private GroupShownPredictions $groupShownPredictions,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(MarkImportedResultUnboxed $message): MarkUnboxedOutcome
    {
        $solvingTime = Uuid::isValid($message->solvingTimeId) ? $this->solvingTimeRepository->findById(Uuid::fromString($message->solvingTimeId)) : null;

        if ($solvingTime === null) {
            return MarkUnboxedOutcome::NotFound;
        }

        if ($solvingTime->unboxed) {
            return MarkUnboxedOutcome::AlreadyUnboxed;
        }

        $row = $solvingTime->createdVia === SolvingTimeSource::SpreadsheetImport ? $this->rowRepository->thatMade($solvingTime->id) : null;

        if ($row === null) {
            return MarkUnboxedOutcome::NotOfAnImport;
        }

        if (($row->parsed['withoutBox'] ?? null) !== true) {
            return MarkUnboxedOutcome::RowDoesNotSayIt;
        }

        // A row of a private puzzle: what was written is kept with the unlisted result that became this one
        $written = $row->made['result'] ?? $this->unlistedPuzzleRepository->resultOfRow($row->id)?->made['result'] ?? null;

        if ($this->isAsWritten($solvingTime, $written) === false) {
            return MarkUnboxedOutcome::ChangedSince;
        }

        if ($message->dryRun) {
            return MarkUnboxedOutcome::WouldMark;
        }

        $groupShownBefore = GroupShownPredictor::fingerprintOf($solvingTime);
        $solvingTime->solvedWithoutBoxAsTheFileSaid();
        $this->solvingTimePredictor->reconstructIfPending($solvingTime);
        $this->groupShownPredictions->forgetIfChanged($solvingTime, $groupShownBefore);

        $memberPlayerIds = $solvingTime->memberPlayerIds();

        foreach ($memberPlayerIds as $memberPlayerId) {
            $this->messageBus->dispatch(new RecalculateBadgesForPlayer($memberPlayerId));
        }

        $this->messageBus->dispatch(new RecalculateXpChainForSolve($solvingTime->id->toString(), $memberPlayerIds));

        return MarkUnboxedOutcome::Marked;
    }

    /**
     * The very facts an Undo compares (ImportRowAdder::resultFacts()); a puzzle merged into another is no edit.
     */
    private function isAsWritten(PuzzleSolvingTime $solvingTime, mixed $written): bool
    {
        if (is_array($written) === false) {
            return false;
        }

        $now = ImportRowAdder::resultFacts($solvingTime);
        $puzzleId = $written['puzzleId'] ?? null;

        if ($puzzleId !== $now['puzzleId'] && is_string($puzzleId)) {
            $puzzleId = $this->puzzleRedirectRepository->findByOldPuzzleId($puzzleId)?->survivorPuzzleId->toString();
        }

        return $puzzleId === $now['puzzleId']
            && ($written['seconds'] ?? null) === $now['seconds']
            && ($written['day'] ?? null) === $now['day']
            && ($written['teamId'] ?? null) === $now['teamId'];
    }
}
