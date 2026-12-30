<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\BorrowerStillHasPuzzle;
use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Message\RemoveBorrowerFromHistory;
use SpeedPuzzling\Web\Repository\LentPuzzleRepository;
use SpeedPuzzling\Web\Repository\LentPuzzleTransferRepository;
use SpeedPuzzling\Web\Repository\OrganizationRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every hand-over of the organization keeps its row and its day, only the name goes: the history reads "A former borrower" there,
 * like after a deleted account. The name is no longer offered in the lend window either (GetOrganizationBorrowers).
 */
#[AsMessageHandler]
readonly final class RemoveBorrowerFromHistoryHandler
{
    public function __construct(
        private OrganizationRepository $organizationRepository,
        private LentPuzzleRepository $lentPuzzleRepository,
        private LentPuzzleTransferRepository $lentPuzzleTransferRepository,
        private CollectionAccess $collectionAccess,
    ) {
    }

    /**
     * @throws OrganizationNotFound also for somebody who is not on its team
     * @throws BorrowerStillHasPuzzle
     */
    public function __invoke(RemoveBorrowerFromHistory $message): void
    {
        $name = trim($message->borrowerName);

        if ($this->collectionAccess->isTeamNow($message->organizationId, $message->playerId) === false) {
            throw new OrganizationNotFound();
        }

        $organization = $this->organizationRepository->get($message->organizationId);

        if ($name === '') {
            return;
        }

        if ($this->lentPuzzleRepository->isLentToName($organization, $name)) {
            throw new BorrowerStillHasPuzzle();
        }

        foreach ($this->lentPuzzleTransferRepository->ofTypedBorrower($organization, $name) as $transfer) {
            $transfer->borrowerNameRemoved($name);
        }
    }
}
