<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\ManufacturerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Repository\ManufacturerRepository;
use SpeedPuzzling\Web\Services\PuzzlePictures\PuzzleBoxPicture;
use SpeedPuzzling\Web\Value\BoxPictureChange;
use SpeedPuzzling\Web\Value\BoxPictureChoice;
use SpeedPuzzling\Web\Value\PuzzleImageChoice;
use SpeedPuzzling\Web\Value\StoredPicture;
use SpeedPuzzling\Web\Value\PuzzleRecordValues;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;

/**
 * Saves a puzzle's catalogue record - every name with its language, brand, pieces, codes, image, box picture and artists. The one
 * place that does it for a change request approval (ApprovePuzzleChangeRequestHandler), the approval of a new
 * puzzle (ApprovePuzzleHandler) and a moderator's direct edit (EditPuzzleHandler).
 *
 * First of all the record version the form was loaded with is compared with the puzzle (PuzzleRecordVersion) -
 * a save over somebody else's newer one is refused. Every value is checked before the first change: a handler
 * that throws after mutating still has its changes flushed by a later flush in the same request. The caller
 * records the returned before/after snapshots in the decision log - they are what the puzzle's history shows.
 */
readonly final class PuzzleRecordUpdater
{
    public function __construct(
        private ManufacturerRepository $manufacturerRepository,
        private PuzzleImageStorage $puzzleImageStorage,
        private ClockInterface $clock,
        private IsPuzzleKeptSecret $isPuzzleKeptSecret,
        private ArtistResolver $artistResolver,
        private PuzzleBoxPicture $puzzleBoxPicture,
    ) {
    }

    /**
     * @param null|string $proposedImage A change request's proposed image - what PuzzleImageChoice::Proposed uses
     *
     * @param null|Player $artistsAddedBy Who a typed new artist is credited to (ArtistResolver) - the moderator, or the
     *                                    player whose change request proposed the artists
     *
     * @return array{before: array<string, null|string|int|bool|list<string>|list<array{name: string, language: null|string}>>, after: array<string, null|string|int|bool|list<string>|list<array{name: string, language: null|string}>>}
     *
     * @param null|Player $boxPictureAddedBy Whose photo the new box picture is (PuzzleRecordValues::$boxPicture)
     *
     * @throws PuzzleChangedMeanwhile The record changed after the form was loaded
     * @throws BoxPictureChangedMeanwhile
     * @throws InvalidPuzzleValues
     * @throws ManufacturerNotFound
     * @param bool $allowSecret an admin's direct edit or change-request approval may correct a secret puzzle
     *
     * @throws PuzzleIsStillSecret A competition keeps the puzzle secret - approved, edited and changed only once revealed
     */
    public function update(
        Puzzle $puzzle,
        PuzzleRecordValues $values,
        null|string $proposedImage = null,
        null|float $proposedImageRatio = null,
        bool $allowSecret = false,
        // What the proposed picture's file carried when uploaded - it comes along (docs/features/upload-image-metadata.md)
        null|UploadedImageMetadata $proposedImageUploadMetadata = null,
        null|Player $artistsAddedBy = null,
        null|Player $boxPictureAddedBy = null,
    ): array {
        // A secret competition puzzle is corrected only by an admin before its reveal ($allowSecret) - never approved,
        // never changed through a player's suggestion
        if ($allowSecret === false && $this->isPuzzleKeptSecret->byId($puzzle->id->toString())) {
            throw new PuzzleIsStillSecret($puzzle->id->toString());
        }

        PuzzleRecordVersion::assertUnchanged($puzzle, $values->recordVersion);

        $values = $values->withBoxPhotoAsOnlyPicture($puzzle);
        $name = trim($values->name);

        if ($name === '' || $values->piecesCount <= 0) {
            throw new InvalidPuzzleValues('Name and pieces count are required.');
        }

        $manufacturer = $values->manufacturerId !== null
            ? $this->manufacturerRepository->get($values->manufacturerId)
            : null;

        if ($values->image === PuzzleImageChoice::Proposed && $proposedImage === null) {
            throw new InvalidPuzzleValues('No image was proposed.');
        }

        if ($values->image === PuzzleImageChoice::Upload && $values->uploadedImage === null) {
            throw new InvalidPuzzleValues('Choose the image to upload.');
        }

        if ($values->image === PuzzleImageChoice::Restored && $values->restoredImage === null) {
            throw new InvalidPuzzleValues('No picture to restore.');
        }

        if ($values->eanAbsent === true && $values->eans->isEmpty() === false) {
            throw new InvalidPuzzleValues('Leave the EAN empty for a box without a barcode.');
        }

        // A suggestion's codes come next to the ones the puzzle has by now - together they may be too many
        if ($values->eans->fitsColumn() === false || $values->brandCodes->fitsColumn() === false) {
            throw new InvalidPuzzleValues('Too many codes for one puzzle - remove some.');
        }

        // Only a growing list can break the cap - a merge may have left more names, editing or removing one must work
        $values->alternativeNames->assertFormLimits(loadedCount: $puzzle->alternativeNames()->count());

        // Ids that exist, names not too long, at most Puzzle::MAX_ARTISTS - nothing is created yet
        if ($values->artists !== null) {
            $this->artistResolver->assertResolvable($values->artists);
        }

        $boxPicture = null;
        $boxPictureChange = self::boxPictureChange($puzzle, $values, $proposedImage, $proposedImageRatio);

        // Last of the checks: it writes the file, and refuses one that cannot be read
        if ($boxPictureChange !== null) {
            $this->puzzleBoxPicture->assertApplicable($puzzle, $boxPictureChange);
            $boxPicture = $this->puzzleBoxPicture->store($boxPictureChange);
        }

        // --- validated, now apply ---

        $before = self::snapshot($puzzle);

        // First of the changes: it refuses a name too long before anything is changed
        $puzzle->changeNames($name, $values->nameLanguage, $values->alternativeNames, $this->clock->now());

        // After the names, which may still refuse: a typed new name becomes an artist here, public at once
        if ($values->artists !== null) {
            $puzzle->changeArtists($this->artistResolver->resolve($values->artists, $artistsAddedBy, $this->clock->now()));
        }
        $puzzle->manufacturer = $manufacturer;
        $puzzle->piecesCount = $values->piecesCount;
        $puzzle->updateProductIdentifiers($values->eans, $values->brandCodes);

        // After the codes: an EAN stored there has cleared it already, and only a puzzle without one is confirmed
        if ($values->eanAbsent !== null) {
            $puzzle->confirmEanAbsent($values->eanAbsent, $this->clock->now());
        }

        // After the fields above: the image's file name is built from the final brand, name and pieces
        if ($values->image === PuzzleImageChoice::Proposed) {
            $this->puzzleImageStorage->useProposed($proposedImage, $proposedImageRatio, $puzzle, $proposedImageUploadMetadata);
        }

        if ($values->image === PuzzleImageChoice::Upload) {
            $this->puzzleImageStorage->storeUploaded($values->uploadedImage, $puzzle);
        }

        if ($values->image === PuzzleImageChoice::Restored) {
            $this->puzzleImageStorage->useCopyOf($values->restoredImage, $values->restoredImageRatio, $puzzle);
        }

        $after = self::snapshot($puzzle);

        // Recorded only by a save that changes it - the history leaves out what a snapshot does not name
        if ($boxPictureChange !== null) {
            $box = $this->puzzleBoxPicture->apply($puzzle, $boxPicture, $boxPictureAddedBy);
            $before['boxImage'] = $box['before'];
            $before['boxImageAddedById'] = $box['beforeAddedById'];
            $after['boxImage'] = $box['after'];
        }

        return [
            'before' => $before,
            'after' => $after,
        ];
    }

    /**
     * The box picture to save, with the file it is copied from: the main picture as it is before this save, or the proposed
     * one. The proposed file itself stays, the change request shows it.
     */
    private static function boxPictureChange(Puzzle $puzzle, PuzzleRecordValues $values, null|string $proposedImage, null|float $proposedImageRatio): null|BoxPictureChange
    {
        $change = $values->boxPicture;

        if ($change?->choice === BoxPictureChoice::FromMain) {
            // Else the same picture would stand on the page twice
            if ($puzzle->image === null || $values->image === PuzzleImageChoice::Keep) {
                throw new InvalidPuzzleValues('The main picture becomes the box picture only when a new one takes its place.');
            }

            return BoxPictureChange::copyOf(new StoredPicture($puzzle->image, $puzzle->imageRatio), $change->shown);
        }

        if ($change?->choice === BoxPictureChoice::FromProposal) {
            if ($proposedImage === null) {
                throw new InvalidPuzzleValues('No image was proposed.');
            }

            return BoxPictureChange::copyOf(new StoredPicture($proposedImage, $proposedImageRatio), $change->shown);
        }

        return $change;
    }

    /**
     * The record as the decision log keeps it - the shape the puzzle's history reads back (PuzzleHistoryChange).
     * Snapshots older than the names list hold a single `alternativeName` string instead of the last two; snapshots
     * before the artists (2026-12) have no `artistIds` / `artistNames`.
     *
     * @return array<string, null|string|int|bool|list<string>|list<array{name: string, language: null|string}>>
     */
    public static function snapshot(Puzzle $puzzle): array
    {
        return [
            'name' => $puzzle->name,
            'nameLanguage' => $puzzle->nameLanguage,
            'alternativeNames' => $puzzle->alternativeNames,
            'manufacturerId' => $puzzle->manufacturer?->id->toString(),
            'manufacturerName' => $puzzle->manufacturer?->name,
            'piecesCount' => $puzzle->piecesCount,
            'ean' => $puzzle->ean,
            'identificationNumber' => $puzzle->identificationNumber,
            'image' => $puzzle->image,
            'eanAbsent' => $puzzle->isEanAbsent(),
            'artistIds' => $puzzle->artistIds(),
            'artistNames' => array_map(static fn (Artist $artist): string => $artist->name, $puzzle->artists()),
        ];
    }
}
