<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LentPuzzle;
use SpeedPuzzling\Web\Entity\LentPuzzleTransfer;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Events\LendingTransfersCompleted;
use SpeedPuzzling\Web\Exceptions\LentPuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Repository\LentPuzzleRepository;
use SpeedPuzzling\Web\Repository\LentPuzzleTransferRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OrganizationCollections\ClubLoanLock;
use SpeedPuzzling\Web\Value\ClubLoanAsItWas;
use SpeedPuzzling\Web\Value\LendingTransfer;
use SpeedPuzzling\Web\Value\TransferType;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Lent puzzles come back, one or thousands with the same few statements before the save. All or nothing: every loan is
 * checked before the first one is written.
 */
readonly final class LoansReturning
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
     * @param list<string> $loanIds
     * @return list<ClubLoanAsItWas> of an organization's loans among them, what Undo needs
     * @throws PlayerNotFound
     * @throws LentPuzzleNotFound gone, or neither at the player's nor theirs nor of a club they record for
     */
    public function return(array $loanIds, string $actingPlayerId): array
    {
        $loans = $this->all($this->lentPuzzleRepository->findByIds($loanIds), $loanIds);
        $clubLoans = array_values(array_filter($loans, static fn (LentPuzzle $loan): bool => $loan->isOrganizations()));

        // A club's loan has many hands: whoever was faster is done now, and this one finds it gone or with somebody else
        if ($clubLoans !== []) {
            // All locked at once, in the one order everybody takes them
            $this->clubLoanLock->lockLoans($clubLoans);
            $ids = array_map(static fn (LentPuzzle $loan): string => $loan->id->toString(), $clubLoans);
            $this->all($this->lentPuzzleRepository->findByIdsNow($ids), $ids);
        }

        $actingPlayer = $this->playerRepository->get($actingPlayerId);
        $onTeam = [];

        foreach ($loans as $loan) {
            if ($this->mayReturn($loan, $actingPlayer, $onTeam) === false) {
                throw new LentPuzzleNotFound();
            }
        }

        $now = $this->clock->now();
        $transfers = [];
        $asTheyWere = [];
        $handOvers = $this->lentPuzzleTransferRepository->idsOfLoans($clubLoans);

        foreach ($loans as $loan) {
            // The lent_puzzle row is deleted below and the FK is SET NULL, so the reference is null from the start: a transfer
            // that still pointed at the removed entity would break the next flush in the same request
            $transfer = new LentPuzzleTransfer(
                Uuid::uuid7(),
                null,
                $loan->currentHolderPlayer,
                $loan->currentHolderName,
                $loan->ownerPlayer,
                $loan->ownerName,
                $now,
                TransferType::Return,
                $loan->puzzle,
                $loan->ownerPlayer,
                $loan->ownerName,
                $loan->organization,
                $loan->collection,
            );
            $this->lentPuzzleTransferRepository->save($transfer);

            if ($loan->organization !== null) {
                $asTheyWere[] = new ClubLoanAsItWas(
                    loanId: $loan->id->toString(),
                    organizationId: $loan->organization->id->toString(),
                    puzzleId: $loan->puzzle->id->toString(),
                    collectionId: $loan->collection?->id->toString(),
                    holderId: $loan->currentHolderPlayer?->id->toString(),
                    holderName: $loan->currentHolderName,
                    lentAt: $loan->lentAt,
                    notes: $loan->notes,
                    transferIds: $handOvers[$loan->id->toString()] ?? [],
                    returnTransferId: $transfer->id->toString(),
                    returnedById: $actingPlayer->id->toString(),
                );
            }

            $transfers[] = new LendingTransfer(
                $transfer->id,
                $loan->puzzle->id,
                TransferType::Return,
                $actingPlayer->id,
                $loan->currentHolderPlayer?->id,
                $loan->ownerPlayer?->id,
                $loan->ownerPlayer?->id,
                $loan->organization?->id,
            );
        }

        if ($transfers === []) {
            return [];
        }

        $this->messageBus->dispatch(new LendingTransfersCompleted($transfers));

        foreach ($loans as $loan) {
            $this->lentPuzzleRepository->delete($loan);
        }

        return $asTheyWere;
    }

    /**
     * @param array<string, LentPuzzle> $found
     * @param list<string> $ids
     * @return list<LentPuzzle> in the order of the ids
     * @throws LentPuzzleNotFound
     */
    private function all(array $found, array $ids): array
    {
        return array_map(
            static fn (string $id): LentPuzzle => $found[strtolower($id)] ?? throw new LentPuzzleNotFound(),
            $ids,
        );
    }

    /**
     * Whoever has it, its owner - and of a club's loan any member of the organization's team, or a librarian for a loan of
     * their collection (organization-collections.md O7, O23).
     *
     * @param array<string, bool> $onTeam organization => is the player on its team; asked once each
     */
    private function mayReturn(LentPuzzle $loan, Player $player, array &$onTeam): bool
    {
        if ($loan->currentHolderPlayer?->id->equals($player->id) === true || $loan->ownerPlayer?->id->equals($player->id) === true) {
            return true;
        }

        if ($loan->organization === null) {
            return false;
        }

        $organizationId = $loan->organization->id->toString();
        $onTeam[$organizationId] ??= $this->collectionAccess->isTeamNow($organizationId, $player->id->toString());

        return $onTeam[$organizationId] || $this->getOrganizationCollectionLoans->isLoanOfLibrarian($loan->id->toString(), $player->id->toString());
    }
}
