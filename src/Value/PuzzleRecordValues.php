<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Puzzle;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A puzzle's catalogue record as a moderator saves it - every field, whether it changes or not.
 * Applied by PuzzleRecordUpdater, for a change request approval, an approval of a new puzzle and a direct edit alike.
 */
readonly final class PuzzleRecordValues
{
    public function __construct(
        public string $name,
        // The main title's language when the box has no English title - null = English, or not known
        public null|string $nameLanguage,
        // Every other name, in order - the whole list as it is saved
        public PuzzleNames $alternativeNames,
        public null|string $manufacturerId,
        public int $piecesCount,
        public EanList $eans,
        public BrandCodeList $brandCodes,
        public PuzzleImageChoice $image = PuzzleImageChoice::Keep,
        // Required for PuzzleImageChoice::Upload
        public null|UploadedFile $uploadedImage = null,
        // The record the form was loaded with (PuzzleRecordVersion) - a save over a newer record is refused; null
        // checks nothing (the internal API, a form rendered before the version existed)
        public null|string $recordVersion = null,
        // Required for PuzzleImageChoice::Restored: the stored picture to copy back (an earlier picture of the puzzle or
        // its originals archive copy) and its ratio, null when it could not be read
        public null|string $restoredImage = null,
        public null|float $restoredImageRatio = null,
        // "The box has no barcode" (Puzzle::confirmEanAbsent()) - null keeps it as it is; any EAN clears it anyway
        public null|bool $eanAbsent = null,
        // The artists in order (docs/features/artists/README.md) - null keeps them as they are (an internal API approval
        // of a request proposing no artists, a restored picture, any form without the artists field); an empty list
        // removes every artist
        public null|ArtistChoices $artists = null,
        // Another box picture or none any more (docs/features/puzzle-pictures.md) - null keeps it as it is
        public null|BoxPictureChange $boxPicture = null,
    ) {
    }

    /**
     * The puzzle as it is now, for a change of its pictures only.
     */
    public static function ofPuzzle(
        Puzzle $puzzle,
        PuzzleImageChoice $image = PuzzleImageChoice::Keep,
        null|StoredPicture $restored = null,
        null|BoxPictureChange $boxPicture = null,
    ): self {
        return new self(
            name: $puzzle->name,
            nameLanguage: $puzzle->nameLanguage,
            alternativeNames: $puzzle->alternativeNames(),
            manufacturerId: $puzzle->manufacturer?->id->toString(),
            piecesCount: $puzzle->piecesCount,
            eans: $puzzle->eans(),
            brandCodes: $puzzle->brandCodes(),
            image: $image,
            restoredImage: $restored?->path,
            restoredImageRatio: $restored?->ratio,
            boxPicture: $boxPicture,
        );
    }

    public function withBoxPicture(BoxPictureChange $change): self
    {
        return clone($this, ['boxPicture' => $change]);
    }

    /**
     * The same values for this puzzle: on one without any picture a photo of its box is its main picture - "Box" never
     * stands on a page alone.
     */
    public function withBoxPhotoAsOnlyPicture(Puzzle $puzzle): self
    {
        if ($puzzle->image !== null || $this->boxPicture === null) {
            return $this;
        }

        // The puzzle had no main picture that could become the box picture
        if ($this->boxPicture->choice === BoxPictureChoice::FromMain) {
            return clone($this, ['boxPicture' => null]);
        }

        if ($this->image !== PuzzleImageChoice::Keep) {
            return $this;
        }

        if ($this->boxPicture->choice === BoxPictureChoice::FromProposal) {
            return clone($this, ['image' => PuzzleImageChoice::Proposed, 'boxPicture' => null]);
        }

        if ($this->boxPicture->photo !== null) {
            return clone($this, [
                'image' => PuzzleImageChoice::Upload,
                'uploadedImage' => $this->boxPicture->photo,
                'boxPicture' => null,
            ]);
        }

        if ($this->boxPicture->copyOf !== null) {
            return clone($this, [
                'image' => PuzzleImageChoice::Restored,
                'restoredImage' => $this->boxPicture->copyOf->path,
                'restoredImageRatio' => $this->boxPicture->copyOf->ratio,
                'boxPicture' => null,
            ]);
        }

        return $this;
    }
}
