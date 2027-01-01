<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UnlistedOwnership;
use SpeedPuzzling\Web\Entity\UnlistedPuzzle;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\CopyPhotoUnreadable;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNameMissing;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\Message\AddUnlistedPuzzle;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UnlistedPuzzleRepository;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoStorage;
use SpeedPuzzling\Web\Services\DataImport\ImportWriteLock;
use SpeedPuzzling\Web\Value\DataImport\ImportPuzzleKey;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedCollectionPlace;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedOwnershipKind;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedPuzzleAdded;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedPuzzleStillThere;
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
 *
 * Put into a collection it gets a mark, never a row of `collection_item`: nothing that reads collections knows of it.
 */
#[AsMessageHandler]
readonly final class AddUnlistedPuzzleHandler
{
    public function __construct(
        private UnlistedPuzzleRepository $unlistedRepository,
        private PlayerRepository $playerRepository,
        private CollectionRepository $collectionRepository,
        private CopyPhotoStorage $photoStorage,
        private ImportWriteLock $lock,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws CollectionNotFound the collection is somebody else's or an organization's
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

        // The form sent again after it went through (Back, a lost answer)
        $sentBefore = $this->unlistedRepository->find($message->unlistedPuzzleId->toString()) === null
            ? null
            : $this->unlistedRepository->getOwnedBy($message->unlistedPuzzleId->toString(), $message->playerId);

        $known = $this->unlistedRepository->ofPlayerByKey($player, $puzzleKey);
        $unlistedPuzzle = $known ?? new UnlistedPuzzle(
            // Sent again with another puzzle in it: that one is new, and neither of them is lost
            id: $sentBefore === null ? $message->unlistedPuzzleId : Uuid::uuid7(),
            player: $player,
            puzzleKey: $puzzleKey,
            name: $name,
            createdAt: $this->clock->now(),
        );

        if ($known === null) {
            $unlistedPuzzle->brandText = $brandText;
            $unlistedPuzzle->piecesCount = $message->piecesCount;
        }

        $unlistedPuzzle->learnedFromRow(null, null, $message->eans, $message->brandCodes, null);

        $matchedBefore = $known?->pairedPuzzleId !== null;

        // Before the picture is stored: a refused collection leaves no file behind
        $movedFrom = $message->place === null || $matchedBefore ? null : $this->putInto($message->place, $unlistedPuzzle, $player);

        if ($message->picture !== null && $matchedBefore === false && $unlistedPuzzle->picturePath === null) {
            $stored = $this->photoStorage->store($player->id->toString(), $message->picture, $message->browserMetadata);
            $unlistedPuzzle->picturedAs($stored->path, $stored->thumbnailPath);
        }

        $this->unlistedRepository->save($unlistedPuzzle);

        return new UnlistedPuzzleAdded(
            $unlistedPuzzle->id->toString(),
            alreadyThere: $known !== null && $known !== $sentBefore,
            movedFrom: $movedFrom,
            matchedBefore: $matchedBefore,
            matchedPuzzleId: $known?->pairedPuzzleId?->toString(),
            stillThere: $matchedBefore || $sentBefore === $unlistedPuzzle ? null : $this->stillThere($sentBefore, $message->place),
        );
    }

    private function stillThere(null|UnlistedPuzzle $sentBefore, null|UnlistedCollectionPlace $place): null|UnlistedPuzzleStillThere
    {
        // Put nowhere: it is still one of the player's unlisted puzzles
        if ($sentBefore === null || $place === null) {
            return $sentBefore === null ? null : new UnlistedPuzzleStillThere($sentBefore->id->toString(), $sentBefore->name);
        }

        $mark = $this->unlistedRepository->ownershipOf($sentBefore, UnlistedOwnershipKind::InCollection);

        return $mark?->isUnlisted() === true && $mark->collection?->id->toString() === $place->collectionId
            ? new UnlistedPuzzleStillThere($sentBefore->id->toString(), $sentBefore->name)
            : null;
    }

    /**
     * @return null|UnlistedCollectionPlace the other collection it was in until now
     *
     * @throws CollectionNotFound
     */
    private function putInto(UnlistedCollectionPlace $place, UnlistedPuzzle $unlistedPuzzle, Player $player): null|UnlistedCollectionPlace
    {
        $collection = $this->collectionRepository->getOwnedBy($place->collectionId, $player);

        // An organization's collection is looked after by a team: nothing private goes there
        if ($collection?->organization !== null) {
            throw new CollectionNotFound();
        }

        $comment = trim($place->comment ?? '');
        $comment = $comment === '' ? null : $comment;
        $mark = $this->unlistedRepository->ownershipOf($unlistedPuzzle, UnlistedOwnershipKind::InCollection);

        if ($mark !== null) {
            // A matched one is an item of the player's collection by now, and that item is what they move
            if ($mark->isUnlisted() === false) {
                return null;
            }

            $before = $mark->collection?->id->toString();
            $mark->movedTo($collection, $comment);

            return $before === $collection?->id->toString() ? null : new UnlistedCollectionPlace($before);
        }

        $this->unlistedRepository->saveOwnership(new UnlistedOwnership(
            id: Uuid::uuid7(),
            unlistedPuzzle: $unlistedPuzzle,
            player: $player,
            kind: UnlistedOwnershipKind::InCollection,
            comment: $comment,
            collectionLabel: null,
            importRowId: null,
            createdAt: $this->clock->now(),
            collection: $collection,
        ));

        return null;
    }
}
