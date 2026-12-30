<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Another box picture for a puzzle, or none any more (docs/features/puzzle-pictures.md) - PuzzleRecordValues::$boxPicture,
 * applied by PuzzleBoxPicture. Not part of PuzzleRecordVersion: a form that does not touch the box picture is not refused
 * because of it. One that does says which one it showed.
 */
readonly final class BoxPictureChange
{
    private function __construct(
        public BoxPictureChoice $choice,
        public null|UploadedFile $photo = null,
        public null|StoredPicture $copyOf = null,
        // The path of the box picture the form showed, '' for none; null checks nothing
        public null|string $shown = null,
    ) {
    }

    public static function upload(UploadedFile $photo, null|string $shown = null): self
    {
        return new self(BoxPictureChoice::Upload, photo: $photo, shown: $shown);
    }

    public static function copyOf(StoredPicture $picture, null|string $shown = null): self
    {
        return new self(BoxPictureChoice::Copy, copyOf: $picture, shown: $shown);
    }

    /**
     * The main picture this save replaces - PuzzleRecordUpdater knows which one that is.
     */
    public static function fromMain(null|string $shown = null): self
    {
        return new self(BoxPictureChoice::FromMain, shown: $shown);
    }

    /**
     * The picture the change request proposes - PuzzleRecordUpdater is given it.
     */
    public static function fromProposal(null|string $shown = null): self
    {
        return new self(BoxPictureChoice::FromProposal, shown: $shown);
    }

    public static function remove(null|string $shown = null): self
    {
        return new self(BoxPictureChoice::Remove, shown: $shown);
    }
}
