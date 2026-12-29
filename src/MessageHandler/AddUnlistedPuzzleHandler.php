<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\UnlistedPuzzle;
use SpeedPuzzling\Web\Exceptions\CopyPhotoUnreadable;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNameMissing;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\Message\AddUnlistedPuzzle;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UnlistedPuzzleRepository;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoStorage;
use SpeedPuzzling\Web\Services\DataImport\ImportWriteLock;
use SpeedPuzzling\Web\Value\DataImport\ImportPuzzleKey;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedPuzzleAdded;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Only a puzzle", kept for the player alone (docs/features/data-import/unlisted-puzzles.md "Added by hand"): writes one row
 * of `unlisted_puzzle` without an import - no catalogue puzzle, no brand, nothing for the moderators.
 *
 * Under the player's import lock, like every writer of these tables: a row of an "Add" with the same puzzle key at the same
 * moment finds this puzzle instead of failing on the unique key. The same puzzle twice is one puzzle: the player is led to
 * the one they have, and a picture is kept only where it has none yet.
 *
 * The picture is stored the way of the photos of a player's copy (CopyPhotoStorage): private objects of the player's own
 * directory with random names, never the images host. When the commit fails after the write nothing names them and the daily
 * prune takes them.
 */
#[AsMessageHandler]
readonly final class AddUnlistedPuzzleHandler
{
    public function __construct(
        private UnlistedPuzzleRepository $unlistedRepository,
        private PlayerRepository $playerRepository,
        private CopyPhotoStorage $photoStorage,
        private ImportWriteLock $lock,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws UnlistedPuzzleNameMissing the name is blank
     * @throws UnlistedPuzzleNotFound the id is somebody else's unlisted puzzle
     * @throws CopyPhotoUnreadable
     * @throws FilesystemException
     */
    public function __invoke(AddUnlistedPuzzle $message): UnlistedPuzzleAdded
    {
        $name = trim($message->name);
        $brandText = trim($message->brandText ?? '');
        $brandText = $brandText === '' ? null : $brandText;
        $puzzleKey = ImportPuzzleKey::of($name, $message->piecesCount, $brandText) ?? throw new UnlistedPuzzleNameMissing();

        $this->lock->lockUntilCommit($message->playerId);
        $player = $this->playerRepository->get($message->playerId);

        // The form sent again after it went through: the same answer
        if ($this->unlistedRepository->find($message->unlistedPuzzleId->toString()) !== null) {
            $sentBefore = $this->unlistedRepository->getOwnedBy($message->unlistedPuzzleId->toString(), $message->playerId);

            return new UnlistedPuzzleAdded($sentBefore->id->toString(), alreadyThere: false);
        }

        $known = $this->unlistedRepository->ofPlayerByKey($player, $puzzleKey);
        $unlistedPuzzle = $known ?? new UnlistedPuzzle(
            id: $message->unlistedPuzzleId,
            player: $player,
            puzzleKey: $puzzleKey,
            name: $name,
            createdAt: $this->clock->now(),
        );

        if ($known === null) {
            $unlistedPuzzle->brandText = $brandText;
            $unlistedPuzzle->piecesCount = $message->piecesCount;
        }

        if ($message->picture !== null && $unlistedPuzzle->picturePath === null) {
            $stored = $this->photoStorage->store($player->id->toString(), $message->picture, $message->browserMetadata);
            $unlistedPuzzle->picturedAs($stored->path, $stored->thumbnailPath);
        }

        $this->unlistedRepository->save($unlistedPuzzle);

        return new UnlistedPuzzleAdded($unlistedPuzzle->id->toString(), alreadyThere: $known !== null);
    }
}
