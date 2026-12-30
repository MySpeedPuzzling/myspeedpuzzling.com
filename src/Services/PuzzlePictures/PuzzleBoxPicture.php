<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzlePictures;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzlePicture;
use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Repository\PuzzlePictureRepository;
use SpeedPuzzling\Web\Value\BoxPictureChange;
use SpeedPuzzling\Web\Value\BoxPictureChoice;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use SpeedPuzzling\Web\Value\PuzzlePictureKind;
use SpeedPuzzling\Web\Value\StoredPicture;

/**
 * Gives a puzzle a box picture, another one or none (docs/features/puzzle-pictures.md) - for PuzzleRecordUpdater, in three
 * steps, because nothing may be refused any more once the first value of the record is changed: assertApplicable(),
 * store(), apply().
 */
readonly final class PuzzleBoxPicture
{
    public function __construct(
        private PuzzlePictureRepository $puzzlePictureRepository,
        private PuzzlePictureStorage $puzzlePictureStorage,
        private IsPuzzleKeptSecret $isPuzzleKeptSecret,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PuzzleIsStillSecret Only taking one away works while the puzzle or its picture is hidden
     * @throws BoxPictureChangedMeanwhile
     */
    public function assertApplicable(Puzzle $puzzle, BoxPictureChange $change): void
    {
        if ($change->choice !== BoxPictureChoice::Remove) {
            $this->assertPuzzleShown($puzzle);
        }

        if ($change->shown !== null && $change->shown !== ($this->puzzlePictureRepository->findBox($puzzle)->path ?? '')) {
            throw new BoxPictureChangedMeanwhile();
        }
    }

    /**
     * The path of the box picture somebody looked at, as long as the puzzle still has that one.
     *
     * @throws BoxPictureChangedMeanwhile
     */
    public function pathAsSeen(Puzzle $puzzle, string $fingerprint): string
    {
        $path = $this->puzzlePictureRepository->findBox($puzzle)?->path;

        if ($path === null || PuzzleImageFingerprint::of($path) !== $fingerprint) {
            throw new BoxPictureChangedMeanwhile();
        }

        return $path;
    }

    /**
     * No box picture comes to a hidden puzzle - not even as a suggestion, its photo says what the puzzle is.
     *
     * @throws PuzzleIsStillSecret
     */
    public function assertPuzzleShown(Puzzle $puzzle): void
    {
        if ($puzzle->isImageHiddenAt($this->clock->now()) || $this->isPuzzleKeptSecret->byId($puzzle->id->toString())) {
            throw new PuzzleIsStillSecret($puzzle->id->toString());
        }
    }

    /**
     * @throws InvalidPuzzleValues The photo cannot be read
     */
    public function store(BoxPictureChange $change): null|StoredPicture
    {
        return match (true) {
            $change->photo !== null => $this->puzzlePictureStorage->storeUploaded($change->photo),
            $change->copyOf !== null => $this->puzzlePictureStorage->copyOf($change->copyOf),
            default => null,
        };
    }

    /**
     * @param null|StoredPicture $picture What store() answered - null takes the box picture away
     * @return array{before: null|string, beforeAddedById: null|string, after: null|string}
     */
    public function apply(Puzzle $puzzle, null|StoredPicture $picture, null|Player $addedBy): array
    {
        $box = $this->puzzlePictureRepository->findBox($puzzle);
        $before = $box?->path;
        // Whoever brings it back later keeps its uploader (EarlierPuzzlePictures::uploader())
        $beforeAddedById = $box?->addedBy?->id->toString();
        $now = $this->clock->now();

        if ($picture === null) {
            if ($box !== null) {
                $this->puzzlePictureRepository->delete($box);
            }

            return ['before' => $before, 'beforeAddedById' => $beforeAddedById, 'after' => null];
        }

        if ($box !== null) {
            $box->replaceWith($picture, $addedBy, $now);
        } else {
            $this->puzzlePictureRepository->save(new PuzzlePicture(
                id: Uuid::uuid7(),
                puzzle: $puzzle,
                kind: PuzzlePictureKind::Box,
                path: $picture->path,
                ratio: $picture->ratio,
                position: 0,
                addedBy: $addedBy,
                addedAt: $now,
            ));
        }

        return ['before' => $before, 'beforeAddedById' => $beforeAddedById, 'after' => $picture->path];
    }
}
