<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * An admin or a moderator adds a puzzle to the catalogue and nothing else - no time, no collection - approved at once:
 * the "Add puzzle" page (`/admin/puzzles/add`, docs/features/puzzle-approvals.md "Adding a puzzle directly"), always with
 * a photo of the box, and the internal API (`POST /internal-api/puzzles`), never with one - besides a competition round's
 * new puzzle (AddPuzzleToCompetitionRound) the one way to add a puzzle without a photo. Players always add through
 * AddPuzzle, whose photo is required (PuzzleBoxPhoto).
 */
readonly final class AddApprovedPuzzle
{
    public function __construct(
        public UuidInterface $puzzleId,
        // The admin or moderator adding it - recorded as who added and who approved it
        public string $reviewerId,
        public string $name,
        // A brand id, or a brand name: an existing brand of that name, else a new one (ManufacturerResolver)
        public string $brand,
        public int $piecesCount,
        public EanList $eans,
        public BrandCodeList $brandCodes,
        // The main title's language when the box has no English title - null = English, or not known
        public null|string $nameLanguage = null,
        public PuzzleNames $alternativeNames = new PuzzleNames(),
        // The artists' names in order - existing ones found by name, new ones created (ArtistResolver)
        public ArtistChoices $artists = new ArtistChoices(),
        public MergeDecisionSource $source = MergeDecisionSource::InternalApi,
        public null|string $note = null,
        // Required from the "Add puzzle" page (the handler refuses it without one), null from the internal API
        public null|UploadedFile $puzzlePhoto = null,
        // What the browser read from the photo before it changed it (docs/features/upload-image-metadata.md)
        public null|UploadedImageMetadata $puzzlePhotoBrowserMetadata = null,
        // "The box has no barcode" - never together with an EAN
        public bool $eanAbsent = false,
        // Hidden by hand until this moment (Puzzle::$hideUntil / $hideImageUntil) - null = public at once
        public null|DateTimeImmutable $hideUntil = null,
        public PuzzleHideMode $hideMode = PuzzleHideMode::Entirely,
        // An unapproved brand (a new one) is approved with the puzzle: nothing else would bring it to a moderator, the
        // approval queue shows brands by their unapproved puzzles
        public bool $approveBrand = false,
    ) {
    }
}
