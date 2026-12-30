<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Message\RemoveUnlistedPuzzle;
use SpeedPuzzling\Web\Repository\UnlistedPuzzleRepository;
use SpeedPuzzling\Web\Services\DataImport\ImportWriteLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * "Remove" (docs/features/data-import/unlisted-puzzles.md): the player's own unlisted puzzle goes with its unlisted
 * results and marks - under the player's import lock, so no row of an "Add" and no step of a pairing writes to it
 * meanwhile. What became a real result or item of a paired puzzle stays where it is: then the unlisted puzzle stays
 * too, with nothing unlisted left on it. Not while a pairing of it is at work. **The records of its pairings stay**
 * when the puzzle goes (`unlisted_pairing.unlisted_puzzle_id` is set to null by the database): they are the audit
 * trail of results that were public for a while.
 *
 * The rows of the import that made them keep saying "added": reading the same file again does not bring them back.
 */
#[AsMessageHandler]
readonly final class RemoveUnlistedPuzzleHandler
{
    public function __construct(
        private UnlistedPuzzleRepository $unlistedRepository,
        private ImportWriteLock $lock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @return bool false: a pairing of it is at work - nothing was removed
     *
     * @throws UnlistedPuzzleNotFound
     */
    public function __invoke(RemoveUnlistedPuzzle $message): bool
    {
        // The lock first, then the read: what "It is this catalogue puzzle" of another tab committed is seen here
        $this->lock->lockUntilCommit($message->playerId);
        $unlistedPuzzle = $this->unlistedRepository->getOwnedBy($message->unlistedPuzzleId, $message->playerId);

        if ($this->unlistedRepository->workingPairingOf($unlistedPuzzle) !== null) {
            return false;
        }

        $somethingIsReal = false;

        foreach ($this->unlistedRepository->resultsOf($unlistedPuzzle) as $result) {
            if ($result->isUnlisted()) {
                $this->unlistedRepository->deleteResult($result);
            } else {
                $somethingIsReal = true;
            }
        }

        foreach ($this->unlistedRepository->ownershipsOf($unlistedPuzzle) as $ownership) {
            if ($ownership->isUnlisted()) {
                $this->unlistedRepository->deleteOwnership($ownership);
            } else {
                $somethingIsReal = true;
            }
        }

        if ($somethingIsReal === false) {
            $files = array_values(array_filter([$unlistedPuzzle->picturePath, $unlistedPuzzle->pictureThumbnailPath]));
            $this->unlistedRepository->delete($unlistedPuzzle);

            // Its private picture goes after the commit: a removal that is rolled back must not lose the file
            if ($files !== []) {
                $this->messageBus->dispatch(new DeleteCopyPhotoObjects($files), [new DispatchAfterCurrentBusStamp()]);
            }
        }

        return true;
    }
}
