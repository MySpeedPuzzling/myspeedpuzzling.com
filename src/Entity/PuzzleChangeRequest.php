<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\ChangeRequestArtists;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\ProposedPicturePlace;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleProposalChanges;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use SpeedPuzzling\Web\Value\PuzzleNamesDiff;
use SpeedPuzzling\Web\Value\PuzzleReportOutdatedReason;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;

#[Entity]
class PuzzleChangeRequest
{
    /**
     * What the proposed picture's file carried when it was uploaded, UploadedImageMetadata::toArray() - read it as
     * proposedImageUploadMetadata(). Null when not known, and once the proposal object is gone: moved to the puzzle on
     * approval (which keeps it from then on) or deleted on rejection (docs/features/upload-image-metadata.md)
     *
     * @var null|array<string, mixed>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, nullable: true)]
    public null|array $proposedImageUploadMetadata = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: 'string', enumType: PuzzleReportStatus::class)]
    public PuzzleReportStatus $status = PuzzleReportStatus::Pending;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|DateTimeImmutable $reviewedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $reviewedBy = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: 'text', nullable: true)]
    public null|string $rejectionReason = null;

    // Why it was closed as outdated (PuzzleReportStatus::Outdated)
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: 'string', nullable: true, enumType: PuzzleReportOutdatedReason::class)]
    public null|PuzzleReportOutdatedReason $outdatedReason = null;

    // The puzzle it was filed on, when a merge moved it onto another one (puzzleMergedInto()) - null = filed on $puzzle
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: UuidType::NAME, nullable: true)]
    public null|UuidInterface $mergedFromPuzzleId = null;

    // Where the puzzle's picture was copied before an approved image_pipeline proposal replaced it
    // (originals/<puzzleId>/<fingerprint>.<ext>, PuzzleOriginalImageArchive) - null for every other request
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $originalArchivePath = null;

    /**
     * The artists as proposed, in order (ChangeRequestArtists): `[{id, name}]` - an existing artist's id with its name,
     * or a typed name nobody has (`id` null - created only when approved). Null = the artists are not part of the
     * proposal, [] = every artist removed. Read it as proposedArtists().
     *
     * @var null|list<array{id: null|string, name: string}>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, nullable: true)]
    public null|array $proposedArtists = null;

    /**
     * The puzzle's artists when it was filed, `[{id, name}]` - null on requests older than the artists.
     *
     * @var null|list<array{id: null|string, name: string}>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, nullable: true)]
    public null|array $originalArtists = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        // No cascade: a merge moves the requests of a puzzle it deletes onto the survivor (puzzleMergedInto()), any other
        // deletion of a puzzle with requests fails instead of losing them
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Puzzle $puzzle,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $reporter,
        #[Immutable]
        #[Column]
        public DateTimeImmutable $submittedAt,
        // Proposed changes (nullable - only set if user proposes change)
        #[Immutable]
        #[Column(nullable: true)]
        public null|string $proposedName = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Manufacturer $proposedManufacturer = null,
        #[Immutable]
        #[Column(nullable: true)]
        public null|int $proposedPiecesCount = null,
        // The code lists as proposed, canonical (EanList::toStored(), BrandCodeList::toStored()): null = not proposed,
        // '' = every code removed. Requests filed before the lists hold whatever the form had, changed or not
        #[Immutable]
        #[Column(nullable: true)]
        public null|string $proposedEan = null,
        #[Immutable]
        #[Column(nullable: true)]
        public null|string $proposedIdentificationNumber = null,
        // Changed only when the same picture gets another name (puzzleImageMoved())
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|string $proposedImage = null,
        #[Immutable]
        #[Column(nullable: true)]
        public null|float $proposedImageRatio = null,
        /**
         * The other names as proposed - the whole list, [{name, language}]; null = the names are not part of the
         * proposal. Approval applies it as a diff against originalAlternativeNames, never as a replacement.
         *
         * @var null|list<array{name: string, language: null|string}>
         */
        #[Immutable]
        #[Column(type: Types::JSONB, nullable: true)]
        public null|array $proposedAlternativeNames = null,
        // The main title's language as proposed (null = English or not known) - proposed only together with the
        // other names (proposedAlternativeNames not null)
        #[Immutable]
        #[Column(length: 16, nullable: true)]
        public null|string $proposedNameLanguage = null,
        // Original values (snapshot at time of request for audit trail)
        #[Immutable]
        #[Column]
        public string $originalName = '',
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: UuidType::NAME, nullable: true)]
        public null|UuidInterface $originalManufacturerId = null,
        #[Immutable]
        #[Column]
        public int $originalPiecesCount = 0,
        #[Immutable]
        #[Column(nullable: true)]
        public null|string $originalEan = null,
        #[Immutable]
        #[Column(nullable: true)]
        public null|string $originalIdentificationNumber = null,
        // Changed only when the same picture gets another name (puzzleImageMoved())
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|string $originalImage = null,
        /**
         * The other names when proposed - null on requests older than the names list
         *
         * @var null|list<array{name: string, language: null|string}>
         */
        #[Immutable]
        #[Column(type: Types::JSONB, nullable: true)]
        public null|array $originalAlternativeNames = null,
        #[Immutable]
        #[Column(length: 16, nullable: true)]
        public null|string $originalNameLanguage = null,
        // The name of the brand this proposal created - the player typed a brand no brand matched (ManufacturerResolver);
        // null when it proposes an existing brand. Kept when the brand is gone: an unused one is deleted on review
        // (ChangeRequestCreatedBrandSettler), the history still shows what was proposed
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|string $createdManufacturerName = null,
        // Who filed it - null only on rows the release before the column wrote (a player's)
        #[Immutable]
        #[Column(type: Types::STRING, nullable: true, enumType: PuzzleChangeRequestSource::class)]
        public null|PuzzleChangeRequestSource $source = PuzzleChangeRequestSource::Player,
        /**
         * What kind of proposal it is, e.g. ["artwork_crop"] (the image pipeline) - null = none
         *
         * @var null|list<string>
         */
        #[Immutable]
        #[Column(type: Types::JSONB, nullable: true)]
        public null|array $tags = null,
        // The pipeline's confidence in the proposal, 0..1
        #[Immutable]
        #[Column(nullable: true)]
        public null|float $confidence = null,
        // The model / version that produced the proposal
        #[Immutable]
        #[Column(nullable: true)]
        public null|string $modelVersion = null,
        // The picture the proposal was made from (PuzzleImageFingerprint of puzzle.image then)
        #[Immutable]
        #[Column(length: 16, nullable: true)]
        public null|string $sourceImageFingerprint = null,
        null|UploadedImageMetadata $proposedImageUploadMetadata = null,
        // "The box has no barcode (EAN)" - true = proposed, null = not part of the proposal (never proposed false: an
        // EAN proposed clears it). Proposed only for a puzzle without an EAN (PuzzleProposalField::EanAbsent)
        #[Immutable]
        #[Column(nullable: true)]
        public null|bool $proposedEanAbsent = null,
        // Whether the puzzle was confirmed as having no barcode when proposed
        #[Immutable]
        #[Column(options: ['default' => false])]
        public bool $originalEanAbsent = false,
        // The artists as proposed - null = not proposed (stored only when they differ from the puzzle's)
        null|ChangeRequestArtists $proposedArtists = null,
        // The puzzle's artists when filed
        null|ChangeRequestArtists $originalArtists = null,
        // Which picture $proposedImage is meant to be - null = the main one (proposesBoxPicture())
        #[Immutable]
        #[Column(length: 16, nullable: true, enumType: ProposedPicturePlace::class)]
        public null|ProposedPicturePlace $proposedImagePlace = null,
        // The path of the box picture it says is wrong, without a new one: another picture by now means there is nothing left
        // to take away (OutdatedPuzzleRequests). Compared on the server only, no page, address or API answer ever holds it
        #[Immutable]
        #[Column(nullable: true)]
        public null|string $wrongBoxPicture = null,
    ) {
        $this->proposedImageUploadMetadata = $proposedImage !== null ? $proposedImageUploadMetadata?->toArray() : null;
        $this->proposedArtists = $proposedArtists?->toArray();
        $this->originalArtists = $originalArtists?->toArray();
    }

    /**
     * A picture of the box, to stand beside the main one - what the player meant, the moderator may answer otherwise.
     */
    public function proposesBoxPicture(): bool
    {
        return $this->proposedImage !== null && $this->proposedImagePlace === ProposedPicturePlace::Box;
    }

    /**
     * The artists as proposed - null when they are not part of the proposal.
     */
    public function proposedArtists(): null|ChangeRequestArtists
    {
        return $this->proposedArtists !== null ? ChangeRequestArtists::fromArray($this->proposedArtists) : null;
    }

    public function originalArtists(): null|ChangeRequestArtists
    {
        return $this->originalArtists !== null ? ChangeRequestArtists::fromArray($this->originalArtists) : null;
    }

    /**
     * An artist it names was merged into another one (ArtistMerger) - the same artist under the survivor, in the
     * proposal and in the puzzle as filed alike, each artist once.
     */
    public function artistMergedInto(string $duplicateArtistId, Artist $into): void
    {
        if ($this->proposedArtists !== null) {
            $this->proposedArtists = ChangeRequestArtists::fromArray($this->proposedArtists)->withArtistMergedInto($duplicateArtistId, $into)->toArray();
        }

        if ($this->originalArtists !== null) {
            $this->originalArtists = ChangeRequestArtists::fromArray($this->originalArtists)->withArtistMergedInto($duplicateArtistId, $into)->toArray();
        }
    }

    public function proposedImageUploadMetadata(): null|UploadedImageMetadata
    {
        return UploadedImageMetadata::fromArray($this->proposedImageUploadMetadata);
    }

    /**
     * The puzzle's picture was copied to the originals archive before this proposal's image replaced it.
     */
    public function originalArchived(string $path): void
    {
        $this->originalArchivePath = $path;
    }

    /**
     * What the proposal does to the other names - empty when it proposes none.
     */
    public function proposedNamesDiff(): PuzzleNamesDiff
    {
        if ($this->proposedAlternativeNames === null) {
            return new PuzzleNamesDiff([], [], []);
        }

        return PuzzleNames::fromArray($this->proposedAlternativeNames)
            ->diff(PuzzleNames::fromArray($this->originalAlternativeNames ?? []));
    }

    /**
     * @param bool $proposedImageUsed the proposed picture became the puzzle's (PuzzleImageStorage::useProposed() moved
     *                                the object) - what is known about its file went with it
     */
    public function approve(Player $reviewedBy, DateTimeImmutable $reviewedAt, bool $proposedImageUsed = false): void
    {
        $this->status = PuzzleReportStatus::Approved;
        $this->reviewedBy = $reviewedBy;
        $this->reviewedAt = $reviewedAt;

        if ($proposedImageUsed) {
            $this->proposedImageUploadMetadata = null;
        }
    }

    public function reject(Player $reviewedBy, DateTimeImmutable $reviewedAt, string $reason): void
    {
        $this->status = PuzzleReportStatus::Rejected;
        $this->reviewedBy = $reviewedBy;
        $this->reviewedAt = $reviewedAt;
        $this->rejectionReason = $reason;
        // The proposed picture is deleted with the rejection (RejectPuzzleChangeRequestHandler)
        $this->proposedImageUploadMetadata = null;
    }

    /**
     * Nothing to review: the catalogue already did what it asked - another proposal, an edit or a merge.
     */
    public function markOutdated(PuzzleReportOutdatedReason $reason, DateTimeImmutable $at): void
    {
        $this->status = PuzzleReportStatus::Outdated;
        $this->reviewedAt = $at;
        $this->outdatedReason = $reason;
    }

    /**
     * The player who suggested it took it back - nobody judged it. Its proposed picture is deleted with it
     * (WithdrawPuzzleChangeRequestHandler).
     */
    public function withdraw(DateTimeImmutable $at): void
    {
        $this->markOutdated(PuzzleReportOutdatedReason::Withdrawn, $at);
        $this->proposedImageUploadMetadata = null;
    }

    /**
     * A person suggested it - not the internal API or the image pipeline in somebody's name. A row of the release before
     * the column was a player's.
     */
    public function isFromPlayer(): bool
    {
        return $this->source === null || $this->source === PuzzleChangeRequestSource::Player;
    }

    /**
     * The puzzle's picture got another name because the puzzle became secret (SecretPuzzleHides) - the same picture, so
     * the request keeps showing it under the new name and the file under the old, guessable one can go. The picture as
     * filed, and the proposed one where it is the puzzle's by now: until February 2026 an approved picture kept the name
     * it was proposed under.
     */
    public function puzzleImageMoved(string $from, string $to): void
    {
        if ($this->originalImage === $from) {
            $this->originalImage = $to;
        }

        if ($this->proposedImage === $from) {
            $this->proposedImage = $to;
        }
    }

    /**
     * Its puzzle was merged into another one - the same puzzle, so the proposal is about that one now (a pending one
     * stays reviewable, a decided one stays in its history). The original values stay as filed - the review shows
     * where they differ from the puzzle now - and so does the puzzle it was filed on.
     */
    public function puzzleMergedInto(Puzzle $survivor): void
    {
        $this->mergedFromPuzzleId ??= $this->puzzle->id;
        $this->puzzle = $survivor;
    }

    /**
     * The merge that moved it was undone - back on the puzzle it was filed on (RevertPuzzleMergeRequestHandler).
     */
    public function puzzleMergeReverted(Puzzle $restoredPuzzle): void
    {
        if ($this->mergedFromPuzzleId?->equals($restoredPuzzle->id) === true) {
            $this->mergedFromPuzzleId = null;
        }

        $this->puzzle = $restoredPuzzle;
    }

    /**
     * The puzzle's EANs with what it proposes: codes add up like the names - a code the puzzle got since stays.
     */
    public function eansOnApproval(): EanList
    {
        return $this->puzzle->eans()->withChangeOf(EanList::fromStored($this->originalEan), EanList::fromStored($this->proposedEan));
    }

    public function brandCodesOnApproval(): BrandCodeList
    {
        return $this->puzzle->brandCodes()->withChangeOf(
            BrandCodeList::fromStored($this->originalIdentificationNumber),
            BrandCodeList::fromStored($this->proposedIdentificationNumber),
        );
    }

    /**
     * Which fields it really changes - its proposed value differs from its own original (PuzzleProposalChanges).
     */
    public function proposedChanges(): PuzzleProposalChanges
    {
        return new PuzzleProposalChanges(
            proposedName: $this->proposedName,
            originalName: $this->originalName,
            proposedManufacturerId: $this->proposedManufacturer?->id->toString(),
            originalManufacturerId: $this->originalManufacturerId?->toString(),
            proposedPiecesCount: $this->proposedPiecesCount,
            originalPiecesCount: $this->originalPiecesCount,
            proposedEan: $this->proposedEan,
            originalEan: $this->originalEan,
            proposedIdentificationNumber: $this->proposedIdentificationNumber,
            originalIdentificationNumber: $this->originalIdentificationNumber,
            proposedImage: $this->proposedImage,
            proposedImagePlace: $this->proposedImagePlace ?? ProposedPicturePlace::Main,
            saysBoxPictureWrong: $this->wrongBoxPicture !== null,
            proposedAlternativeNames: $this->proposedAlternativeNames !== null ? PuzzleNames::fromArray($this->proposedAlternativeNames) : null,
            originalAlternativeNames: $this->originalAlternativeNames !== null ? PuzzleNames::fromArray($this->originalAlternativeNames) : null,
            proposedNameLanguage: $this->proposedNameLanguage,
            originalNameLanguage: $this->originalNameLanguage,
            proposedEanAbsent: $this->proposedEanAbsent,
            originalEanAbsent: $this->originalEanAbsent,
            proposedArtists: $this->proposedArtists(),
            originalArtists: $this->originalArtists(),
        );
    }

    /**
     * Whether its puzzle has every value it proposes already - the fields it changes only (PuzzleProposalChanges): the
     * rest of its snapshot is the puzzle as it was, and may differ from the puzzle now because another proposal changed
     * it since. Errs on "something left": a proposed image is a new file, a brand it created is no brand of any puzzle
     * yet, and other names count as applied only when applying them changes nothing - a moderator decides anything
     * less clear.
     */
    public function nothingLeftToApply(): bool
    {
        // A box picture said to be wrong: the puzzle does not know its other pictures (OutdatedPuzzleRequests does)
        if ($this->hasProposedChanges() === false || $this->proposedImage !== null || $this->wrongBoxPicture !== null) {
            return false;
        }

        // The brand it created was deleted unused - what it proposed is no brand to compare with
        if ($this->proposedManufacturer === null && $this->createdManufacturerName !== null) {
            return false;
        }

        $puzzle = $this->puzzle;
        $changes = $this->proposedChanges();

        if ($changes->changes(PuzzleProposalField::Name) && $this->proposedName !== $puzzle->name) {
            return false;
        }

        if ($changes->changes(PuzzleProposalField::Manufacturer) && $this->proposedManufacturer?->id->equals($puzzle->manufacturer?->id) !== true) {
            return false;
        }

        if ($changes->changes(PuzzleProposalField::PiecesCount) && $this->proposedPiecesCount !== $puzzle->piecesCount) {
            return false;
        }

        if ($changes->changes(PuzzleProposalField::Ean) && $this->eansOnApproval()->equals($puzzle->eans()) === false) {
            return false;
        }

        if ($changes->changes(PuzzleProposalField::EanAbsent) && $puzzle->isEanAbsent() === false) {
            return false;
        }

        if ($changes->changes(PuzzleProposalField::IdentificationNumber) && $this->brandCodesOnApproval()->equals($puzzle->brandCodes()) === false) {
            return false;
        }

        // A typed name counts as the artist of that name, created since by another proposal or an edit
        if ($changes->changes(PuzzleProposalField::Artists) && $this->proposedArtists()?->sameAs($puzzle->artists()) !== true) {
            return false;
        }

        if ($this->proposedAlternativeNames !== null) {
            $names = $puzzle->alternativeNames();

            if ($this->proposedNamesDiff()->applyTo($names)->cleanedFor($puzzle->name)->toArray() !== $names->toArray()) {
                return false;
            }

            // The main title's language is part of the proposal only when it differs from the one it was filed with
            if ($changes->changes(PuzzleProposalField::NameLanguage) && $this->proposedNameLanguage !== $puzzle->nameLanguage) {
                return false;
            }
        }

        return true;
    }

    public function hasProposedChanges(): bool
    {
        return $this->proposedName !== null
            || $this->proposedManufacturer !== null
            || $this->proposedPiecesCount !== null
            || $this->proposedEan !== null
            || $this->proposedIdentificationNumber !== null
            || $this->proposedImage !== null
            || $this->wrongBoxPicture !== null
            || $this->proposedAlternativeNames !== null
            || $this->proposedEanAbsent === true
            || $this->proposedArtists !== null;
    }

    /**
     * The proposed brand was merged into another one - keep proposing the same
     * brand under its surviving record instead of losing the proposal.
     */
    public function proposedManufacturerMergedInto(Manufacturer $into): void
    {
        $this->proposedManufacturer = $into;
        // It proposes an existing brand now - the one it created is gone
        $this->createdManufacturerName = null;
    }

    /**
     * The brand this proposal created was not used and is deleted - the proposal keeps its name only.
     */
    public function createdManufacturerDeleted(): void
    {
        $this->proposedManufacturer = null;
    }

    /**
     * The brand the puzzle had when this was submitted was merged into another one - it is the same
     * brand under its surviving record. Left on the deleted id, the review would show the original
     * brand as "not set" and a brand change that the merge already made.
     */
    public function originalManufacturerMergedInto(Manufacturer $into): void
    {
        $this->originalManufacturerId = $into->id;
    }
}
