<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LentPuzzleTransfer;
use SpeedPuzzling\Web\Events\LendingTransferCompleted;
use SpeedPuzzling\Web\Exceptions\LentPuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ReturnLentPuzzle;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Repository\LentPuzzleRepository;
use SpeedPuzzling\Web\Repository\LentPuzzleTransferRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\TransferType;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\OrganizationCollections\ClubLoanLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class ReturnLentPuzzleHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private LentPuzzleRepository $lentPuzzleRepository,
        private LentPuzzleTransferRepository $lentPuzzleTransferRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private CollectionAccess $collectionAccess,
        private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        private ClubLoanLock $clubLoanLock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws LentPuzzleNotFound
     */
    public function __invoke(ReturnLentPuzzle $message): void
    {
        $lentPuzzle = $this->lentPuzzleRepository->get($message->lentPuzzleId);

        // A club's loan has many hands: whoever was faster is done now, and this one finds it gone or with somebody else
        if ($lentPuzzle->isOrganizations()) {
            $this->clubLoanLock->lockLoans([$lentPuzzle]);
            $lentPuzzle = $this->lentPuzzleRepository->getNow($message->lentPuzzleId);
        }

        $actingPlayer = $this->playerRepository->get($message->actingPlayerId);

        // Verify the acting player is either the current holder or the owner
        $isCurrentHolder = $lentPuzzle->currentHolderPlayer !== null
            && $lentPuzzle->currentHolderPlayer->id->equals($actingPlayer->id);
        $isOwner = $lentPuzzle->ownerPlayer !== null
            && $lentPuzzle->ownerPlayer->id->equals($actingPlayer->id);

        // A club's loan: any member of the organization's team records the return, and a librarian that of a loan of
        // their collection (organization-collections.md O7, O23)
        $isTheClub = $lentPuzzle->organization !== null
            && $this->recordsForTheClub($lentPuzzle->organization->id->toString(), $lentPuzzle->id->toString(), $actingPlayer->id->toString());

        if (!$isCurrentHolder && !$isOwner && !$isTheClub) {
            throw new LentPuzzleNotFound();
        }

        // Record the return transfer. The lent_puzzle row is deleted below and the FK is
        // SET NULL, so the reference is null from the start: a transfer that still pointed
        // at the removed entity would break the next flush in the same request (batch returns).
        $transfer = new LentPuzzleTransfer(
            Uuid::uuid7(),
            null,
            $lentPuzzle->currentHolderPlayer,
            $lentPuzzle->currentHolderName,
            $lentPuzzle->ownerPlayer,
            $lentPuzzle->ownerName,
            $this->clock->now(),
            TransferType::Return,
            $lentPuzzle->puzzle,
            $lentPuzzle->ownerPlayer,
            $lentPuzzle->ownerName,
            $lentPuzzle->organization,
            $lentPuzzle->collection,
        );

        $this->lentPuzzleTransferRepository->save($transfer);

        $this->messageBus->dispatch(new LendingTransferCompleted(
            $transfer->id,
            $lentPuzzle->puzzle->id,
            TransferType::Return,
            $actingPlayer->id,
            $lentPuzzle->currentHolderPlayer?->id,
            $lentPuzzle->ownerPlayer?->id,
            $lentPuzzle->ownerPlayer?->id,
            $lentPuzzle->organization?->id,
        ));

        // Delete the lent puzzle record (puzzle is returned to owner)
        $this->lentPuzzleRepository->delete($lentPuzzle);
    }

    private function recordsForTheClub(string $organizationId, string $loanId, string $playerId): bool
    {
        return $this->collectionAccess->isTeamNow($organizationId, $playerId)
            || $this->getOrganizationCollectionLoans->isLoanOfLibrarian($loanId, $playerId);
    }
}
