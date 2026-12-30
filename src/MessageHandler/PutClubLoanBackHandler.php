<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\LentPuzzle;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleLentAgain;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\PutClubLoanBack;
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
use SpeedPuzzling\Web\Value\ClubLoanAsItWas;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The very same loan with its start, note, collection and hand-overs, and the return gone from the history. Nobody is told: a
 * return to an organization told nobody either (docs/features/undo.md "The return of a club's loan").
 */
#[AsMessageHandler]
readonly final class PutClubLoanBackHandler
{
    public function __construct(
        private OrganizationRepository $organizationRepository,
        private CollectionRepository $collectionRepository,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private LentPuzzleRepository $lentPuzzleRepository,
        private LentPuzzleTransferRepository $lentPuzzleTransferRepository,
        private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        private CollectionAccess $collectionAccess,
        private IdLock $idLock,
        private ClubLoanLock $clubLoanLock,
    ) {
    }

    /**
     * @throws PuzzleLentAgain somebody has it since: one open loan per organization and puzzle
     * @throws CanNotBePutBack it was lent and came back since, the collection left the organization, an account or the puzzle is
     *         gone, or the player may not record the organization's loans any more
     */
    public function __invoke(PutClubLoanBack $message): void
    {
        $was = $message->loan;

        try {
            $collection = $this->collectionOf($was);
            // Under it nobody lends or returns this puzzle for the organization
            $this->clubLoanLock->lockPuzzles($was->organizationId, [$was->puzzleId]);

            $organization = $this->organizationRepository->get($was->organizationId);
            $puzzle = $this->puzzleRepository->get($was->puzzleId);
            $holder = $was->holderId !== null ? $this->playerRepository->get($was->holderId) : null;
        } catch (CollectionNotFound | OrganizationNotFound | PuzzleNotFound | PlayerNotFound) {
            throw new CanNotBePutBack();
        }

        if (
            $this->collectionAccess->isTeamNow($was->organizationId, $message->playerId) === false
            && $this->getOrganizationCollectionLoans->wasLoanOfLibrarian($was, $message->playerId) === false
        ) {
            throw new CanNotBePutBack();
        }

        $open = $this->lentPuzzleRepository->findByOrganizationAndPuzzleNow($organization, $puzzle);

        if ($open !== null) {
            // Undo tapped twice: it is there already
            if ($open->id->toString() !== $was->loanId) {
                throw new PuzzleLentAgain();
            }

            return;
        }

        $latest = $this->lentPuzzleTransferRepository->latestOfOrganization($organization, $puzzle);

        // Lent and returned once more since: this return is a part of the history now
        if ($latest === null || $latest->id->toString() !== $was->returnTransferId) {
            throw new CanNotBePutBack();
        }

        $loan = LentPuzzle::ofOrganization(Uuid::fromString($was->loanId), $puzzle, $organization, $collection, $holder, $was->holderName, $was->lentAt, $was->notes);
        $this->lentPuzzleRepository->save($loan);

        foreach ($this->lentPuzzleTransferRepository->findByIds($was->transferIds) as $transfer) {
            $transfer->returnTakenBack($loan);
        }

        $this->lentPuzzleTransferRepository->delete($latest);
    }

    /**
     * Locked first, always before the loans (ClubLoanLock): somebody may be taking it out of the organization
     *
     * @throws CollectionNotFound
     */
    private function collectionOf(ClubLoanAsItWas $was): null|Collection
    {
        if ($was->collectionId === null) {
            return null;
        }

        $collection = $this->collectionRepository->get($was->collectionId);
        $this->idLock->lockUntilCommit($collection->id);
        $this->collectionRepository->refresh($collection);

        return $collection->organization?->id->toString() === $was->organizationId ? $collection : throw new CollectionNotFound();
    }
}
