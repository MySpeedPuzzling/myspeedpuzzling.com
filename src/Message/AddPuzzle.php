<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Locked per puzzle: the form sent again corrects the puzzle it added the first time (Puzzle::correctNewlyAdded()),
 * which must not overlap with its approval - nor with a second copy of the same submit creating it twice.
 */
readonly final class AddPuzzle implements SerializedByLock
{
    public function __construct(
        public UuidInterface $puzzleId,
        public string $userId,
        public string $puzzleName,
        public string $brand,
        public int $piecesCount,
        // Required: a new puzzle is never created without a photo of its box (PuzzleBoxPhoto)
        public UploadedFile $puzzlePhoto,
        public EanList $eans,
        public BrandCodeList $brandCodes,
        // Names of other boxes of the puzzle (docs/features/puzzle-names/) - the add form's "+ name in another language"
        public PuzzleNames $alternativeNames = new PuzzleNames(),
        // What the browser read from the box photo before it shrank it (BrowserImageSummary) - stored when the photo
        // that arrived has no EXIF of its own (docs/features/upload-image-metadata.md)
        public null|UploadedImageMetadata $puzzlePhotoBrowserMetadata = null,
        // Saved with "Don't show this result yet" (docs/features/hidden-results.md §18): created secret - a secret file
        // name and both hide dates set in the same insert, only its adder sees it - until its result is shown
        public bool $keepSecret = false,
        // The main title's language when the box has no English title - null = English, or not known
        public null|string $nameLanguage = null,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleRecordVersion::lockKey($this->puzzleId->toString());
    }
}
