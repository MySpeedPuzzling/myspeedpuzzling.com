<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\LentPuzzle;
use SpeedPuzzling\Web\Entity\LentPuzzleTransfer;
use SpeedPuzzling\Web\Events\LendingTransfersCompleted;
use SpeedPuzzling\Web\Events\PuzzlesBorrowed;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\LendOrganizationPuzzles;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\LentPuzzleRepository;
use SpeedPuzzling\Web\Repository\LentPuzzleTransferRepository;
use SpeedPuzzling\Web\Repository\OrganizationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\OrganizationCollections\ClubLoanLock;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\LendingTransfer;
use SpeedPuzzling\Web\Value\TransferType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/collections/organization-collections.md O7: the club lends - free, any team member, only puzzles that
 * are in one of the organization's collections. A librarian lends what is in the collection they look after (O23).
 * All or nothing: a puzzle outside them refuses the whole batch.
 */
#[AsMessageHandler]
readonly final class LendOrganizationPuzzlesHandler
{
    public function __construct(
        private OrganizationRepository $organizationRepository,
        private CollectionRepository $collectionRepository,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private LentPuzzleRepository $lentPuzzleRepository,
        private LentPuzzleTransferRepository $lentPuzzleTransferRepository,
        private CollectionAccess $collectionAccess,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        private IdLock $idLock,
        private ClubLoanLock $clubLoanLock,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CollectionNotFound not on the team and not a librarian of the collection (any more)
     * @throws OrganizationCollectionNotPossible a puzzle is in none of the organization's collections, or the acting player
     *         would borrow one that is lent out, or a librarian hand on a loan of another collection, or somebody lent,
     *         returned or passed one on since the sender looked
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     */
    public function __invoke(LendOrganizationPuzzles $message): void
    {
        $organization = $this->organizationRepository->get($message->organizationId);
        $organizationId = $organization->id->toString();

        $isTeam = $this->collectionAccess->isTeamNow($organizationId, $message->actingPlayerId);
        $collection = $this->lentFrom($message, $organizationId, $isTeam);

        $puzzleIds = array_values(array_unique(array_filter($message->puzzleIds, static fn (string $id): bool => Uuid::isValid($id))));

        // Everything below is read under it: a loan or a return of somebody else is done by now, or waits for this one
        $this->clubLoanLock->lockPuzzles($organizationId, $puzzleIds);

        $shelved = $this->getOrganizationCollectionLoans->onShelf($organizationId, $puzzleIds, $collection?->id->toString());

        if ($puzzleIds === [] || count($shelved) !== count($puzzleIds)) {
            throw OrganizationCollectionNotPossible::notOnShelf();
        }

        $states = $message->seen === [] ? [] : $this->getOrganizationCollectionLoans->states($organizationId, $puzzleIds);

        foreach ($message->seen as $seen) {
            if (($states[strtolower($seen->puzzleId)] ?? null) !== $seen->state) {
                throw OrganizationCollectionNotPossible::lentOutAlready();
            }
        }

        $borrower = $message->borrowerPlayerId !== null ? $this->playerRepository->get($message->borrowerPlayerId) : null;
        $borrowerName = $borrower === null ? $message->borrowerName : null;
        $actingPlayerId = Uuid::fromString($message->actingPlayerId);
        $now = $this->clock->now();
        $lending = [];

        foreach ($puzzleIds as $puzzleId) {
            $puzzle = $this->puzzleRepository->get($puzzleId);
            $this->secretPuzzleAccess->assertPuzzleWritableBy($puzzle, $message->actingPlayerId);
            $loan = $this->lentPuzzleRepository->findByOrganizationAndPuzzleNow($organization, $puzzle);

            // Out of another collection of the organization: not the librarian's to hand on (O23)
            if ($loan !== null && $isTeam === false && $this->getOrganizationCollectionLoans->isLoanOfLibrarian($loan->id->toString(), $message->actingPlayerId) === false) {
                throw OrganizationCollectionNotPossible::lentOut();
            }

            // "Borrow it myself", or the own #code picked, of a puzzle that is out: whoever has the puzzle would lose it without a word
            if ($loan !== null && $borrower?->id->equals($actingPlayerId) === true) {
                throw OrganizationCollectionNotPossible::lentOutAlready();
            }

            $lending[] = [$puzzle, $loan];
        }

        $transfers = [];

        foreach ($lending as [$puzzle, $loan]) {
            $type = TransferType::InitialLend;
            $previousHolder = null;
            $previousHolderName = null;

            if ($loan !== null) {
                // Out already: the club hands it to somebody else
                $type = TransferType::Pass;
                $previousHolder = $loan->currentHolderPlayer;
                $previousHolderName = $loan->currentHolderName;
                $loan->changeCurrentHolder($borrower, $borrowerName);
                $loan->changeNotes($message->notes);

                if ($collection !== null) {
                    $loan->lentOnFrom($collection);
                }
            } else {
                $loan = LentPuzzle::ofOrganization(Uuid::uuid7(), $puzzle, $organization, $collection, $borrower, $borrowerName, $now, $message->notes);
                $this->lentPuzzleRepository->save($loan);
            }

            // The club's side names no player (O7)
            $transfer = new LentPuzzleTransfer(
                Uuid::uuid7(),
                $loan,
                $previousHolder,
                $previousHolderName,
                $borrower,
                $borrowerName,
                $now,
                $type,
                $puzzle,
                null,
                null,
                $organization,
                $loan->collection,
            );
            $this->lentPuzzleTransferRepository->save($transfer);

            $transfers[] = new LendingTransfer(
                $transfer->id,
                $puzzle->id,
                $type,
                $actingPlayerId,
                $previousHolder?->id,
                $borrower?->id,
                null,
                $organization->id,
            );
        }

        $this->messageBus->dispatch(new LendingTransfersCompleted($transfers));

        if ($borrower !== null) {
            $this->messageBus->dispatch(new PuzzlesBorrowed(
                $borrower->id->toString(),
                array_map(static fn (LendingTransfer $transfer): string => $transfer->puzzleId->toString(), $transfers),
            ));
        }
    }

    /**
     * The collection the loan is of - a librarian always names one they look after, the team may name none
     *
     * @throws CollectionNotFound
     */
    private function lentFrom(LendOrganizationPuzzles $message, string $organizationId, bool $isTeam): null|Collection
    {
        if ($message->collectionId === null) {
            return $isTeam ? null : throw new CollectionNotFound();
        }

        $collection = $this->collectionRepository->get($message->collectionId);
        // Taken out of the organization at this moment: read again once that is done. The collection's lock always comes before
        // the loans' (ClubLoanLock)
        $this->idLock->lockUntilCommit($collection->id);
        $this->collectionRepository->refresh($collection);

        if (
            $collection->organization?->id->toString() !== $organizationId
            || ($isTeam === false && $this->collectionAccess->isLibrarianNow($collection, $message->actingPlayerId) === false)
        ) {
            throw new CollectionNotFound();
        }

        return $collection;
    }
}
