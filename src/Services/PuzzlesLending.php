<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LentPuzzle;
use SpeedPuzzling\Web\Entity\LentPuzzleTransfer;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Events\LendingTransfersCompleted;
use SpeedPuzzling\Web\Events\PuzzlesBorrowed;
use SpeedPuzzling\Web\Repository\LentPuzzleRepository;
use SpeedPuzzling\Web\Repository\LentPuzzleTransferRepository;
use SpeedPuzzling\Web\Value\LendingTransfer;
use SpeedPuzzling\Web\Value\TransferType;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A player's puzzles go to somebody, one or thousands with the same few statements before the save - written down by the
 * owner ("Lend to …") or by the borrower ("Borrow from …"). Whoever calls it has checked the people and the puzzles
 * (SecretPuzzleAccess). A club lends through LendOrganizationPuzzlesHandler.
 */
readonly final class PuzzlesLending
{
    public function __construct(
        private LentPuzzleRepository $lentPuzzleRepository,
        private LentPuzzleTransferRepository $lentPuzzleTransferRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param Player $actingPlayer the owner or the borrower
     * @param list<Puzzle> $puzzles the same one twice is one loan
     */
    public function lend(
        Player $actingPlayer,
        null|Player $owner,
        null|string $ownerName,
        null|Player $borrower,
        null|string $borrowerName,
        array $puzzles,
        null|string $notes,
    ): void {
        if ($puzzles === []) {
            return;
        }

        $byId = [];

        foreach ($puzzles as $puzzle) {
            $byId[$puzzle->id->toString()] = $puzzle;
        }

        $puzzleIds = array_keys($byId);
        $lentAlready = match (true) {
            $owner !== null => $this->lentPuzzleRepository->findByOwnerAndPuzzles($owner, $puzzleIds),
            // The same loan written down again. Somebody else's from the same name is not this one
            $ownerName !== null && $borrower !== null => $this->lentPuzzleRepository->findByOwnerNameHeldBy($borrower, $ownerName, $puzzleIds),
            default => [],
        };
        $now = $this->clock->now();
        $transfers = [];

        foreach ($byId as $puzzleId => $puzzle) {
            $lentPuzzle = $lentAlready[$puzzleId] ?? null;
            $type = TransferType::InitialLend;
            $previousHolder = null;
            $previousHolderName = null;

            if ($lentPuzzle !== null) {
                // With somebody already: it goes on from them
                $type = TransferType::Pass;
                $previousHolder = $lentPuzzle->currentHolderPlayer;
                $previousHolderName = $lentPuzzle->currentHolderName;
                $lentPuzzle->changeCurrentHolder($borrower, $borrowerName);
                $lentPuzzle->changeNotes($notes);
            } else {
                $lentPuzzle = new LentPuzzle(Uuid::uuid7(), $puzzle, $owner, $ownerName, $borrower, $borrowerName, $now, $notes);
                $this->lentPuzzleRepository->save($lentPuzzle);
            }

            $transfer = new LentPuzzleTransfer(
                Uuid::uuid7(),
                $lentPuzzle,
                $previousHolder,
                $previousHolderName,
                $borrower,
                $borrowerName,
                $now,
                $type,
                $puzzle,
                $owner,
                $ownerName,
            );
            $this->lentPuzzleTransferRepository->save($transfer);

            $transfers[] = new LendingTransfer(
                $transfer->id,
                $puzzle->id,
                $type,
                $actingPlayer->id,
                $previousHolder?->id,
                $borrower?->id,
                $owner?->id,
            );
        }

        $this->messageBus->dispatch(new LendingTransfersCompleted($transfers));

        if ($borrower !== null) {
            $this->messageBus->dispatch(new PuzzlesBorrowed($borrower->id->toString(), $puzzleIds));
        }
    }
}
