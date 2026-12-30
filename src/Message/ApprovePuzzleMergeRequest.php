<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\MergeDecisionConfidence;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Locked on the survivor, and on the merge request itself (requestLockKey() - shared with RejectPuzzleMergeRequest), so
 * two reviewers deciding one request at once - each picking another survivor, or one rejecting - wait for each other
 * and the later one finds it decided (PuzzleMergeRequestAlreadyReviewed). The handler then locks the row of every puzzle of the merge (the
 * survivor and the ones it deletes, SELECT … FOR UPDATE) before it compares the record versions: an edit or an EAN link
 * of a merged puzzle committed before is seen by that check (the merge is refused), one committing later waits until
 * the merge committed.
 */
readonly final class ApprovePuzzleMergeRequest implements SerializedByLocks
{
    /**
     * @param array<string, string> $recordVersions Puzzle id => the PuzzleRecordVersion the review was loaded with,
     *                                              for every reported puzzle - a puzzle left out is not checked
     *                                              (the internal API without recordVersions)
     * @param array<string, string> $boxPicturesShown
     */
    public function __construct(
        public string $mergeRequestId,
        public string $reviewerId,
        public string $survivorPuzzleId,
        public string $mergedName,
        // Null = the survivor's own - the codes of every merged puzzle are added either way (a merge never drops one)
        public null|EanList $mergedEans,
        public null|BrandCodeList $mergedBrandCodes,
        public int $mergedPiecesCount,
        public null|string $mergedManufacturerId,
        public null|string $selectedImagePuzzleId,
        // Where the decision came from, and - for reviews done in bulk - how sure it
        // was and why. Kept on the audit record so a merge can be re-examined later.
        public MergeDecisionSource $decisionSource = MergeDecisionSource::AdminUi,
        public null|MergeDecisionConfidence $decisionConfidence = null,
        public null|string $decisionNote = null,
        // The main title's language (null = English or not known), false = not given: the language the puzzles know
        // for mergedName (PuzzleMergeNames::nameLanguageOf()) - with or without mergedAlternativeNames
        public null|false|string $mergedNameLanguage = false,
        // The reviewer's other names (the merge review's names editor) - null = every name of the puzzles
        // (PuzzleMergeNames::alternativeNames())
        public null|PuzzleNames $mergedAlternativeNames = null,
        public array $recordVersions = [],
        // The reviewer's new photo of the box - used instead of every reported puzzle's image (selectedImagePuzzleId)
        public null|UploadedFile $uploadedImage = null,
        // The reviewer's artists in order (the merge review's picker) - null = every artist of the puzzles, the
        // survivor's first, up to Puzzle::MAX_ARTISTS
        public null|ArtistChoices $mergedArtists = null,
        // The reported puzzle whose main picture stays as the box picture of the merged one - null = none does
        public null|string $keptAsBoxPuzzleId = null,
        // Puzzle id => the box picture the review showed for it, '' for none - looked at only when one is kept. A puzzle
        // left out is not checked
        public array $boxPicturesShown = [],
    ) {
    }

    /**
     * "Yes, the same" of the player who has just added the merged puzzle: no moderator looks at it, so the handler checks once
     * more that nobody can lose anything (JustAddedPuzzle), and the older puzzle stays exactly as it is - its record is not
     * looked at here.
     */
    public static function ofJustAddedPuzzle(string $mergeRequestId, string $playerId, string $olderPuzzleId): self
    {
        return new self(
            mergeRequestId: $mergeRequestId,
            reviewerId: $playerId,
            survivorPuzzleId: $olderPuzzleId,
            mergedName: '',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 0,
            mergedManufacturerId: null,
            selectedImagePuzzleId: null,
            decisionSource: MergeDecisionSource::JustAdded,
        );
    }

    public function lockKey(): string
    {
        return PuzzleRecordVersion::lockKey($this->survivorPuzzleId);
    }

    public function moreLockKeys(): array
    {
        return [self::requestLockKey($this->mergeRequestId)];
    }

    /**
     * The key every decision of one merge request holds - approving and rejecting it never overlap.
     */
    public static function requestLockKey(string $mergeRequestId): string
    {
        return 'puzzle-merge-request-' . strtolower($mergeRequestId);
    }
}
