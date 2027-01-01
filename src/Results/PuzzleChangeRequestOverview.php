<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\GetPuzzlePictures;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\ChangeRequestArtists;
use SpeedPuzzling\Web\Value\PictureAnswer;
use SpeedPuzzling\Web\Value\ProposedPicturePlace;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNameLanguageChoices;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleNamesDiff;
use SpeedPuzzling\Web\Value\PuzzleProposalChanges;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;
use SpeedPuzzling\Web\Value\PuzzleReportOutdatedReason;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;

readonly final class PuzzleChangeRequestOverview
{
    /**
     * @param list<string> $tags
     */
    public function __construct(
        public string $id,
        public PuzzleReportStatus $status,
        public DateTimeImmutable $submittedAt,
        public null|DateTimeImmutable $reviewedAt,
        public null|string $rejectionReason,
        public string $puzzleId,
        public string $puzzleName,
        public int $puzzlePiecesCount,
        public null|string $puzzleImage,
        public null|float $puzzleImageRatio,
        public null|string $puzzleManufacturerName,
        public PuzzleNames $puzzleAlternativeNames,
        // The main title's language when the box has no English title
        public null|string $puzzleNameLanguage,
        // The puzzle's record as it is now (PuzzleRecordVersion) - what the review form sends back
        public string $puzzleRecordVersion,
        public null|string $puzzleManufacturerId,
        public null|string $puzzleEan,
        public null|string $puzzleIdentificationNumber,
        public string $reporterId,
        public null|string $reporterName,
        public null|string $reporterCode,
        public null|string $reviewerId,
        public null|string $reviewerName,
        public null|string $proposedName,
        public null|string $proposedManufacturerId,
        public null|string $proposedManufacturerName,
        public null|int $proposedPiecesCount,
        public null|string $proposedEan,
        public null|string $proposedIdentificationNumber,
        public null|string $proposedImage,
        // The other names as proposed - null = the names are not part of the proposal
        public null|PuzzleNames $proposedAlternativeNames,
        // The main title's language as proposed, together with the other names only
        public null|string $proposedNameLanguage,
        public null|string $originalName,
        public null|string $originalManufacturerId,
        public null|string $originalManufacturerName,
        public null|int $originalPiecesCount,
        public null|string $originalEan,
        public null|string $originalIdentificationNumber,
        public null|string $originalImage,
        // Null on requests older than the names list
        public null|PuzzleNames $originalAlternativeNames,
        public null|string $originalNameLanguage,
        // The brand the proposal created (PuzzleChangeRequest::$createdManufacturerName) - kept when it was deleted unused
        public null|string $createdManufacturerName = null,
        // Who added the puzzle and when - filled on the detail page only (GetPuzzleChangeRequests::byId())
        public null|DateTimeImmutable $puzzleAddedAt = null,
        public null|string $puzzleAddedById = null,
        public null|string $puzzleAddedByName = null,
        public null|string $puzzleAddedByCode = null,
        // Closed without a review (PuzzleReportStatus::Outdated)
        public null|PuzzleReportOutdatedReason $outdatedReason = null,
        // Filed on another puzzle, merged into this one since (PuzzleChangeRequest::puzzleMergedInto()) - the original
        // values are that puzzle's
        public null|string $mergedFromPuzzleId = null,
        // Who filed it - a row of the release before the column was a player's
        public PuzzleChangeRequestSource $source = PuzzleChangeRequestSource::Player,
        // The image pipeline's metadata (docs/features/insights/README.md "Artwork crops")
        public array $tags = [],
        public null|float $confidence = null,
        public null|string $modelVersion = null,
        // The puzzle's picture the proposal was made from (PuzzleImageFingerprint) - null for a player's
        public null|string $sourceImageFingerprint = null,
        // "No barcode on the box": the puzzle now, as proposed (true, or null = not proposed), the puzzle when proposed
        public bool $puzzleEanAbsent = false,
        public null|bool $proposedEanAbsent = null,
        public bool $originalEanAbsent = false,
        // The puzzle's artists now, in order
        public PuzzleArtists $puzzleArtists = new PuzzleArtists(),
        // The artists as proposed (null = not proposed) and when proposed - with the artists' names of now; an artist
        // deleted since has `id` null and its name then (ChangeRequestArtists::sql())
        public null|ChangeRequestArtists $proposedArtists = null,
        public null|ChangeRequestArtists $originalArtists = null,
        // The box picture beside the main one (GetPuzzlePictures) - never while the puzzle or its picture is hidden, and
        // none may come then (PuzzleBoxPicture)
        public null|string $puzzleBoxImage = null,
        public bool $puzzleHidden = false,
        // Which of the puzzle's pictures the proposed one is meant to be
        public ProposedPicturePlace $proposedImagePlace = ProposedPicturePlace::Main,
        // It says that the box picture of now is wrong, without a new one - which one it means never leaves the server
        public bool $saysBoxPictureWrong = false,
        // Filled on the detail page only (GetPuzzleChangeRequests::byId())
        public int $puzzleResults = 0,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        $id = $row['id'];
        assert(is_string($id));
        $status = $row['status'];
        assert(is_string($status));
        $submittedAt = $row['submitted_at'];
        assert(is_string($submittedAt));
        $reviewedAt = $row['reviewed_at'];
        assert(is_string($reviewedAt) || $reviewedAt === null);
        $puzzleId = $row['puzzle_id'];
        assert(is_string($puzzleId));
        $puzzleName = $row['puzzle_name'];
        assert(is_string($puzzleName));
        $puzzlePiecesCount = $row['puzzle_pieces_count'];
        assert(is_int($puzzlePiecesCount));
        $reporterId = $row['reporter_id'];
        assert(is_string($reporterId));
        $puzzleAlternativeNames = PuzzleNames::fromJson(is_string($row['puzzle_alternative_names'] ?? null) ? $row['puzzle_alternative_names'] : null);
        $puzzleNameLanguage = is_string($row['puzzle_name_language'] ?? null) ? $row['puzzle_name_language'] : null;
        $puzzleManufacturerId = is_string($row['puzzle_manufacturer_id'] ?? null) ? $row['puzzle_manufacturer_id'] : null;
        $puzzleEan = is_string($row['puzzle_ean'] ?? null) ? $row['puzzle_ean'] : null;
        $puzzleIdentificationNumber = is_string($row['puzzle_identification_number'] ?? null) ? $row['puzzle_identification_number'] : null;
        $puzzleArtists = PuzzleArtists::fromJson($row['puzzle_artists'] ?? null);

        return new self(
            id: $id,
            status: PuzzleReportStatus::from($status),
            submittedAt: new DateTimeImmutable($submittedAt),
            reviewedAt: $reviewedAt !== null ? new DateTimeImmutable($reviewedAt) : null,
            rejectionReason: is_string($row['rejection_reason']) ? $row['rejection_reason'] : null,
            puzzleId: $puzzleId,
            puzzleName: $puzzleName,
            puzzlePiecesCount: $puzzlePiecesCount,
            puzzleImage: is_string($row['puzzle_image']) ? $row['puzzle_image'] : null,
            puzzleImageRatio: is_numeric($row['puzzle_image_ratio'] ?? null) ? (float) $row['puzzle_image_ratio'] : null,
            puzzleManufacturerName: is_string($row['puzzle_manufacturer_name']) ? $row['puzzle_manufacturer_name'] : null,
            puzzleAlternativeNames: $puzzleAlternativeNames,
            puzzleNameLanguage: $puzzleNameLanguage,
            // The image as stored - `puzzle_image` hides one under embargo
            puzzleRecordVersion: PuzzleRecordVersion::of(
                name: $puzzleName,
                nameLanguage: $puzzleNameLanguage,
                alternativeNames: $puzzleAlternativeNames,
                manufacturerId: $puzzleManufacturerId,
                piecesCount: $puzzlePiecesCount,
                ean: $puzzleEan,
                identificationNumber: $puzzleIdentificationNumber,
                image: is_string($row['puzzle_record_image'] ?? null) ? $row['puzzle_record_image'] : null,
                eanAbsent: ($row['puzzle_ean_absent'] ?? false) === true,
                artistIds: $puzzleArtists->ids(),
            ),
            puzzleManufacturerId: $puzzleManufacturerId,
            puzzleEan: $puzzleEan,
            puzzleIdentificationNumber: $puzzleIdentificationNumber,
            reporterId: $reporterId,
            reporterName: is_string($row['reporter_name']) ? $row['reporter_name'] : null,
            reporterCode: is_string($row['reporter_code']) ? $row['reporter_code'] : null,
            reviewerId: is_string($row['reviewer_id']) ? $row['reviewer_id'] : null,
            reviewerName: is_string($row['reviewer_name']) ? $row['reviewer_name'] : null,
            proposedName: is_string($row['proposed_name']) ? $row['proposed_name'] : null,
            proposedManufacturerId: is_string($row['proposed_manufacturer_id']) ? $row['proposed_manufacturer_id'] : null,
            proposedManufacturerName: is_string($row['proposed_manufacturer_name']) ? $row['proposed_manufacturer_name'] : null,
            proposedPiecesCount: is_int($row['proposed_pieces_count']) ? $row['proposed_pieces_count'] : null,
            proposedEan: is_string($row['proposed_ean']) ? $row['proposed_ean'] : null,
            proposedIdentificationNumber: is_string($row['proposed_identification_number']) ? $row['proposed_identification_number'] : null,
            proposedImage: is_string($row['proposed_image']) ? $row['proposed_image'] : null,
            proposedAlternativeNames: is_string($row['proposed_alternative_names'] ?? null) ? PuzzleNames::fromJson($row['proposed_alternative_names']) : null,
            proposedNameLanguage: is_string($row['proposed_name_language'] ?? null) ? $row['proposed_name_language'] : null,
            originalName: is_string($row['original_name']) ? $row['original_name'] : null,
            originalManufacturerId: is_string($row['original_manufacturer_id']) ? $row['original_manufacturer_id'] : null,
            originalManufacturerName: is_string($row['original_manufacturer_name']) ? $row['original_manufacturer_name'] : null,
            originalPiecesCount: is_int($row['original_pieces_count']) ? $row['original_pieces_count'] : null,
            originalEan: is_string($row['original_ean']) ? $row['original_ean'] : null,
            originalIdentificationNumber: is_string($row['original_identification_number']) ? $row['original_identification_number'] : null,
            originalImage: is_string($row['original_image']) ? $row['original_image'] : null,
            originalAlternativeNames: is_string($row['original_alternative_names'] ?? null) ? PuzzleNames::fromJson($row['original_alternative_names']) : null,
            originalNameLanguage: is_string($row['original_name_language'] ?? null) ? $row['original_name_language'] : null,
            createdManufacturerName: is_string($row['created_manufacturer_name'] ?? null) ? $row['created_manufacturer_name'] : null,
            puzzleAddedAt: is_string($row['puzzle_added_at'] ?? null) ? new DateTimeImmutable($row['puzzle_added_at']) : null,
            puzzleAddedById: is_string($row['puzzle_added_by_id'] ?? null) ? $row['puzzle_added_by_id'] : null,
            puzzleAddedByName: is_string($row['puzzle_added_by_name'] ?? null) ? $row['puzzle_added_by_name'] : null,
            puzzleAddedByCode: is_string($row['puzzle_added_by_code'] ?? null) ? $row['puzzle_added_by_code'] : null,
            outdatedReason: is_string($row['outdated_reason'] ?? null) ? PuzzleReportOutdatedReason::tryFrom($row['outdated_reason']) : null,
            mergedFromPuzzleId: is_string($row['merged_from_puzzle_id'] ?? null) ? $row['merged_from_puzzle_id'] : null,
            source: is_string($row['source'] ?? null) ? (PuzzleChangeRequestSource::tryFrom($row['source']) ?? PuzzleChangeRequestSource::Player) : PuzzleChangeRequestSource::Player,
            tags: self::tags($row['tags'] ?? null),
            confidence: is_numeric($row['confidence'] ?? null) ? (float) $row['confidence'] : null,
            modelVersion: is_string($row['model_version'] ?? null) ? $row['model_version'] : null,
            sourceImageFingerprint: is_string($row['source_image_fingerprint'] ?? null) ? $row['source_image_fingerprint'] : null,
            puzzleEanAbsent: ($row['puzzle_ean_absent'] ?? false) === true,
            proposedEanAbsent: is_bool($row['proposed_ean_absent'] ?? null) ? $row['proposed_ean_absent'] : null,
            originalEanAbsent: ($row['original_ean_absent'] ?? false) === true,
            puzzleArtists: $puzzleArtists,
            puzzleBoxImage: GetPuzzlePictures::fromJson(is_string($row['puzzle_box_picture'] ?? null) ? $row['puzzle_box_picture'] : null)?->path,
            puzzleHidden: ($row['puzzle_hidden'] ?? false) === true,
            proposedImagePlace: ProposedPicturePlace::fromStored(is_string($row['proposed_image_place'] ?? null) ? $row['proposed_image_place'] : null),
            saysBoxPictureWrong: ($row['says_box_picture_wrong'] ?? false) === true,
            proposedArtists: ChangeRequestArtists::fromJson($row['proposed_artists'] ?? null),
            originalArtists: ChangeRequestArtists::fromJson($row['original_artists'] ?? null),
            puzzleResults: is_int($row['puzzle_results'] ?? null) ? $row['puzzle_results'] : 0,
        );
    }

    /**
     * @return list<string>
     */
    private static function tags(mixed $value): array
    {
        if (is_string($value) === false) {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];
    }

    public function isFromImagePipeline(): bool
    {
        return $this->source === PuzzleChangeRequestSource::ImagePipeline;
    }

    /**
     * The puzzle has another picture now than the one the proposal was made from - approving it would replace that
     * newer picture. Known only for the image pipeline's proposals (they name the picture) and while the picture shows.
     */
    public function pictureChangedSinceProposed(): bool
    {
        if ($this->sourceImageFingerprint === null || $this->puzzleImage === null) {
            return false;
        }

        return PuzzleImageFingerprint::of($this->puzzleImage) !== $this->sourceImageFingerprint;
    }

    /**
     * What may become of the proposed picture, or of the box picture called wrong, in their fixed order. Without a main picture there is nothing to stand
     * beside, and a hidden puzzle gets no box picture - its photo says what the puzzle is.
     *
     * @return list<PictureAnswer>
     */
    public function pictureAnswers(): array
    {
        return match (true) {
            $this->saysBoxPictureWrong => [PictureAnswer::Keep, PictureAnswer::BoxAway],
            $this->puzzleImage === null || $this->puzzleHidden => [PictureAnswer::NewMain, PictureAnswer::Keep],
            default => PictureAnswer::toPicture(),
        };
    }

    /**
     * The answer that does what was suggested - it says so on the page, and the request's own page starts with it. A photo
     * of the box of a puzzle without any picture is its main one; while the puzzle is hidden none does it: null.
     */
    public function suggestedPictureAnswer(): null|PictureAnswer
    {
        if ($this->saysBoxPictureWrong) {
            return PictureAnswer::BoxAway;
        }

        if ($this->hasImageChange() === false) {
            return null;
        }

        return match (true) {
            $this->proposesBoxPicture() === false => PictureAnswer::NewMain,
            $this->puzzleHidden => null,
            $this->puzzleImage === null => PictureAnswer::NewMain,
            default => PictureAnswer::NewIsBox,
        };
    }

    /**
     * A picture of the box, to stand beside the main one.
     */
    public function proposesBoxPicture(): bool
    {
        return $this->proposedImage !== null && $this->proposedImagePlace === ProposedPicturePlace::Box;
    }

    /**
     * Which fields it really changes (PuzzleProposalChanges) - the rest of its snapshot is the puzzle as it was.
     */
    public function proposedChanges(): PuzzleProposalChanges
    {
        return new PuzzleProposalChanges(
            proposedName: $this->proposedName,
            originalName: $this->originalName ?? '',
            proposedManufacturerId: $this->proposedManufacturerId,
            originalManufacturerId: $this->originalManufacturerId,
            proposedPiecesCount: $this->proposedPiecesCount,
            originalPiecesCount: $this->originalPiecesCount ?? 0,
            proposedEan: $this->proposedEan,
            originalEan: $this->originalEan,
            proposedIdentificationNumber: $this->proposedIdentificationNumber,
            originalIdentificationNumber: $this->originalIdentificationNumber,
            proposedImage: $this->proposedImage,
            proposedImagePlace: $this->proposedImagePlace,
            saysBoxPictureWrong: $this->saysBoxPictureWrong,
            proposedAlternativeNames: $this->proposedAlternativeNames,
            originalAlternativeNames: $this->originalAlternativeNames,
            proposedNameLanguage: $this->proposedNameLanguage,
            originalNameLanguage: $this->originalNameLanguage,
            proposedEanAbsent: $this->proposedEanAbsent,
            originalEanAbsent: $this->originalEanAbsent,
            proposedArtists: $this->proposedArtists,
            originalArtists: $this->originalArtists,
        );
    }

    public function hasNameChange(): bool
    {
        return $this->proposedChanges()->changes(PuzzleProposalField::Name);
    }

    /**
     * What the proposal does to the other names (PuzzleNames::diff() of the proposed list against the list when
     * proposed) - empty when it proposes none.
     */
    public function proposedNamesDiff(): PuzzleNamesDiff
    {
        if ($this->proposedAlternativeNames === null) {
            return new PuzzleNamesDiff([], [], []);
        }

        return $this->proposedAlternativeNames->diff($this->originalAlternativeNames ?? new PuzzleNames());
    }

    public function hasAlternativeNamesChange(): bool
    {
        return $this->proposedNamesDiff()->isEmpty() === false;
    }

    public function hasNameLanguageChange(): bool
    {
        return $this->proposedAlternativeNames !== null && $this->proposedNameLanguage !== $this->originalNameLanguage;
    }

    /**
     * The other names the review starts from: the puzzle's names now with the proposal applied as a diff - names
     * changed by somebody else since it was proposed stay.
     */
    public function reviewAlternativeNames(): PuzzleNames
    {
        return $this->proposedNamesDiff()->applyTo($this->puzzleAlternativeNames);
    }

    public function reviewNameLanguage(): null|string
    {
        return $this->hasNameLanguageChange() ? $this->proposedNameLanguage : $this->puzzleNameLanguage;
    }

    public function hasNamesProposal(): bool
    {
        return $this->hasNameChange() || $this->hasNameLanguageChange() || $this->hasAlternativeNamesChange();
    }

    /**
     * What the player proposed for the names, one line each - "Kruh barev: Mušle (Czech)". The admin pages are English.
     *
     * @return list<array{kind: 'main_title'|'main_title_language'|'added'|'changed'|'removed', before: null|string, after: null|string}>
     */
    public function proposedNameChanges(): array
    {
        $changes = [];

        if ($this->hasNameChange()) {
            $changes[] = ['kind' => 'main_title', 'before' => $this->originalName, 'after' => $this->proposedName];
        }

        if ($this->hasNameLanguageChange()) {
            $changes[] = [
                'kind' => 'main_title_language',
                'before' => $this->originalNameLanguage !== null ? PuzzleNameLanguageChoices::label($this->originalNameLanguage, 'en') : null,
                'after' => $this->proposedNameLanguage !== null ? PuzzleNameLanguageChoices::label($this->proposedNameLanguage, 'en') : null,
            ];
        }

        $diff = $this->proposedNamesDiff();

        foreach ($diff->added as $added) {
            $changes[] = ['kind' => 'added', 'before' => null, 'after' => self::shown($added)];
        }

        foreach ($diff->changed as $changed) {
            $changes[] = ['kind' => 'changed', 'before' => self::shown($changed['from']), 'after' => self::shown($changed['to'])];
        }

        foreach ($diff->removed as $removed) {
            $changes[] = ['kind' => 'removed', 'before' => self::shown($removed), 'after' => null];
        }

        return $changes;
    }

    /**
     * What it proposes in a few words, one entry a field - "Pieces: 1500", "EAN: + 4005555011897". The admin pages are
     * English.
     *
     * @return list<string>
     */
    public function proposedInShort(): array
    {
        $names = $this->proposedNamesDiff();
        $changedNames = array_map(static fn (array $change): string => self::shown($change['to']), $names->changed);
        $short = [
            'Main title' => $this->hasNameChange() ? $this->proposedName : null,
            'Language of the main title' => $this->hasNameLanguageChange()
                ? ($this->proposedNameLanguage !== null ? PuzzleNameLanguageChoices::label($this->proposedNameLanguage, 'en') : 'none')
                : null,
            'Other names' => $this->hasAlternativeNamesChange()
                ? self::addedAndRemoved([...array_map(self::shown(...), $names->added), ...$changedNames], array_map(self::shown(...), $names->removed))
                : null,
            'Brand' => $this->hasManufacturerChange() ? $this->proposedManufacturerShownName() : null,
            'Pieces' => $this->hasPiecesCountChange() ? (string) $this->proposedPiecesCount : null,
            'EAN' => $this->hasEanChange()
                ? self::codesChange(EanList::fromStored($this->originalEan)->display(), EanList::fromStored($this->proposedEan)->display())
                : null,
            'Brand code' => $this->hasIdentificationNumberChange()
                ? self::codesChange(BrandCodeList::fromStored($this->originalIdentificationNumber)->codes(), BrandCodeList::fromStored($this->proposedIdentificationNumber)->codes())
                : null,
            'Artists' => $this->hasArtistsChange() ? implode(', ', $this->proposedArtists?->names() ?? []) : null,
        ];
        $lines = [];

        foreach ($short as $label => $value) {
            if ($value !== null) {
                $lines[] = $label . ': ' . ($value !== '' ? $value : 'none');
            }
        }

        if ($this->hasEanAbsentChange()) {
            $lines[] = 'No barcode on the box';
        }

        if ($this->hasImageChange()) {
            $lines[] = $this->proposesBoxPicture() ? 'Box picture' : 'Image';
        }

        if ($this->saysBoxPictureWrong) {
            $lines[] = 'Box picture is wrong';
        }

        return $lines;
    }

    /**
     * What it does to the codes, one a line - "+ 4005555011897", "- 4005556147090"; the whole list when only its order
     * changes. Two suggestions of the same field read the same way, so they compare.
     *
     * @return list<string>
     */
    public function eanChangeLines(): array
    {
        $changes = $this->proposedChanges();

        return self::codeLines($changes->addedEans()->display(), $changes->removedEans()->display(), EanList::fromStored($this->proposedEan)->display());
    }

    /**
     * @return list<string>
     */
    public function brandCodeChangeLines(): array
    {
        $changes = $this->proposedChanges();

        return self::codeLines($changes->addedBrandCodes()->display(), $changes->removedBrandCodes()->display(), BrandCodeList::fromStored($this->proposedIdentificationNumber)->display());
    }

    /**
     * What it proposes for the fields of one card of the review, one a line - for the card of another request about the
     * same field (OtherProposal). Empty when it leaves the field alone; the picture is shown, not written.
     *
     * @return list<string>
     */
    public function proposedFor(string $card): array
    {
        return match ($card) {
            'Names' => $this->nameLines(),
            'Brand' => $this->hasManufacturerChange() ? [$this->proposedManufacturerShownName() ?? ''] : [],
            'Pieces' => $this->hasPiecesCountChange() ? [(string) $this->proposedPiecesCount] : [],
            // The two say the opposite of each other, so each card shows both
            'EAN', 'No barcode on the box' => match (true) {
                $this->hasEanChange() => $this->eanChangeLines(),
                $this->hasEanAbsentChange() => ['No barcode on the box'],
                default => [],
            },
            'Brand code' => $this->hasIdentificationNumberChange() ? $this->brandCodeChangeLines() : [],
            'Artists' => $this->hasArtistsChange() ? [implode(', ', $this->proposedArtists?->names() ?? []) ?: 'none'] : [],
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    private function nameLines(): array
    {
        return array_map(static fn (array $change): string => match ($change['kind']) {
            'main_title' => 'Main title: ' . $change['after'],
            'main_title_language' => 'Main title language: ' . ($change['after'] ?? 'English, or not known'),
            'added' => '+ ' . $change['after'],
            'changed' => $change['before'] . ' → ' . $change['after'],
            'removed' => '- ' . $change['before'],
        }, $this->proposedNameChanges());
    }

    /**
     * @param list<string> $added
     * @param list<string> $removed
     * @param list<string> $all
     *
     * @return list<string>
     */
    private static function codeLines(array $added, array $removed, array $all): array
    {
        return $added === [] && $removed === [] ? $all : [
            ...array_map(static fn (string $code): string => '+ ' . $code, $added),
            ...array_map(static fn (string $code): string => '- ' . $code, $removed),
        ];
    }

    /**
     * @param list<string> $before
     * @param list<string> $after
     */
    private static function codesChange(array $before, array $after): string
    {
        $change = self::addedAndRemoved(array_values(array_diff($after, $before)), array_values(array_diff($before, $after)));

        return $change !== '' ? $change : 'another order';
    }

    /**
     * @param list<string> $added
     * @param list<string> $removed
     */
    private static function addedAndRemoved(array $added, array $removed): string
    {
        return implode(' ', [
            ...array_map(static fn (string $value): string => '+ ' . $value, $added),
            ...array_map(static fn (string $value): string => '- ' . $value, $removed),
        ]);
    }

    private static function shown(PuzzleName $name): string
    {
        return $name->name . ($name->language !== null ? ' (' . PuzzleNameLanguageChoices::label($name->language, 'en') . ')' : '');
    }

    public function hasManufacturerChange(): bool
    {
        return $this->proposedChanges()->changes(PuzzleProposalField::Manufacturer);
    }

    /**
     * The proposal created the brand it proposes - a name the player typed. Approving it approves the brand.
     */
    public function proposesCreatedManufacturer(): bool
    {
        return $this->createdManufacturerName !== null && $this->proposedManufacturerId !== null;
    }

    /**
     * The proposed brand's name - also of a brand the proposal created and the review deleted unused.
     */
    public function proposedManufacturerShownName(): null|string
    {
        return $this->proposedManufacturerName ?? $this->createdManufacturerName;
    }

    public function hasPiecesCountChange(): bool
    {
        return $this->proposedChanges()->changes(PuzzleProposalField::PiecesCount);
    }

    /**
     * "6000, not 1500" for a puzzle people have solved: they may have solved one bag of it, and the whole would take
     * their results over (docs/features/puzzle-approvals.md "Verify before you merge").
     */
    public function mayBeOneBagOfABiggerPuzzle(): bool
    {
        return $this->hasPiecesCountChange()
            && $this->proposedPiecesCount > 2 * $this->puzzlePiecesCount
            && $this->puzzleResults > 0;
    }

    public function hasEanChange(): bool
    {
        return $this->proposedChanges()->changes(PuzzleProposalField::Ean);
    }

    public function hasIdentificationNumberChange(): bool
    {
        return $this->proposedChanges()->changes(PuzzleProposalField::IdentificationNumber);
    }

    /**
     * The codes the review starts from: the puzzle's now with what the proposal adds and removes
     * (EanList::withChangeOf()) - a code that came since stays.
     */
    public function reviewEans(): EanList
    {
        $now = EanList::fromStored($this->puzzleEan);

        return $this->hasEanChange()
            ? $now->withChangeOf(EanList::fromStored($this->originalEan), EanList::fromStored($this->proposedEan))
            : $now;
    }

    public function reviewBrandCodes(): BrandCodeList
    {
        $now = BrandCodeList::fromStored($this->puzzleIdentificationNumber);

        return $this->hasIdentificationNumberChange()
            ? $now->withChangeOf(BrandCodeList::fromStored($this->originalIdentificationNumber), BrandCodeList::fromStored($this->proposedIdentificationNumber))
            : $now;
    }

    public function hasEanAbsentChange(): bool
    {
        return $this->proposedChanges()->changes(PuzzleProposalField::EanAbsent);
    }

    public function hasArtistsChange(): bool
    {
        return $this->proposedChanges()->changes(PuzzleProposalField::Artists);
    }

    /**
     * The artists the review starts from, as the picker sends them (an id, or ArtistChoices::NEW_PREFIX + a name): the
     * proposed ones when it proposes artists - an artist deleted since by its name, so approving creates it again -
     * the puzzle's now otherwise.
     *
     * @return list<string>
     */
    public function reviewArtists(): array
    {
        if ($this->hasArtistsChange() && $this->proposedArtists !== null) {
            return $this->proposedArtists->toSubmitted();
        }

        return $this->puzzleArtists->ids();
    }

    /**
     * The proposed artists as the review's picker holds them: [{value, text}] - an id, or ArtistChoices::NEW_PREFIX + a
     * name for a new one (or one deleted since).
     *
     * @return list<array{value: string, text: string}>
     */
    public function proposedArtistsForPicker(): array
    {
        return array_map(
            static fn (array $artist): array => ['value' => $artist['id'] ?? ArtistChoices::NEW_PREFIX . $artist['name'], 'text' => $artist['name']],
            $this->proposedArtists->artists ?? [],
        );
    }

    /**
     * The puzzle's artists now as the review's picker holds them: [{value, text}].
     *
     * @return list<array{value: string, text: string}>
     */
    public function puzzleArtistsForPicker(): array
    {
        return array_map(
            static fn (array $artist): array => ['value' => $artist['id'], 'text' => $artist['name']],
            $this->puzzleArtists->artists,
        );
    }

    /**
     * The puzzle has other artists now than when the artists were proposed.
     */
    public function artistsChangedSinceProposed(): bool
    {
        return $this->originalArtists !== null
            && ChangeRequestArtists::fromPuzzleArtists($this->puzzleArtists)->equals($this->originalArtists) === false;
    }

    public function hasImageChange(): bool
    {
        return $this->proposedImage !== null;
    }

    /**
     * What else the request proposes besides a picture, as the queue's labels - empty when it is a picture only.
     *
     * @return list<string>
     */
    public function otherProposedChanges(): array
    {
        return array_keys(array_filter([
            'Name' => $this->hasNameChange(),
            'Other names' => $this->hasNameLanguageChange() || $this->hasAlternativeNamesChange(),
            'Brand' => $this->hasManufacturerChange() || $this->proposesCreatedManufacturer(),
            'Pieces' => $this->hasPiecesCountChange(),
            'EAN' => $this->hasEanChange(),
            'No barcode on the box' => $this->hasEanAbsentChange(),
            'Brand code' => $this->hasIdentificationNumberChange(),
            'Artists' => $this->hasArtistsChange(),
        ]));
    }

    /**
     * A new picture, or a box picture called wrong, and nothing else - what the picture review decides on its own (approving there applies the picture
     * only, rejecting rejects the whole request, so anything more is reviewed on the request's page).
     */
    public function proposesOnlyAPicture(): bool
    {
        return ($this->hasImageChange() || $this->saysBoxPictureWrong) && $this->otherProposedChanges() === [];
    }

    public function hasAnyChange(): bool
    {
        return $this->hasNamesProposal()
            || $this->hasManufacturerChange()
            || $this->hasPiecesCountChange()
            || $this->hasEanChange()
            || $this->hasEanAbsentChange()
            || $this->hasIdentificationNumberChange()
            || $this->hasArtistsChange()
            || $this->hasImageChange()
            || $this->saysBoxPictureWrong;
    }

    /**
     * The fields this proposal changes that the puzzle has another value of now than when it was proposed - another
     * proposal or an edit changed them since. Approving with the proposed value replaces that newer value, so the
     * review says so - also when another suggestion for the same field was approved first.
     * The admin pages are English.
     *
     * @return list<string>
     */
    public function changedSinceProposed(): array
    {
        $changed = [
            'Main title' => $this->hasNameChange() && $this->originalName !== null && $this->puzzleName !== $this->originalName,
            'Brand' => $this->hasManufacturerChange() && $this->puzzleManufacturerId !== $this->originalManufacturerId,
            'Pieces' => $this->hasPiecesCountChange() && $this->puzzlePiecesCount !== $this->originalPiecesCount,
            // Codes add up (reviewEans()) - only a proposal that takes one away is worth a second look
            'EAN' => $this->hasEanChange()
                && array_diff(EanList::fromStored($this->originalEan)->display(), EanList::fromStored($this->proposedEan)->display()) !== []
                && EanList::fromStored($this->puzzleEan)->equals(EanList::fromStored($this->originalEan)) === false,
            // An EAN came meanwhile - the box has a barcode after all, approving it is refused
            'No barcode on the box' => $this->hasEanAbsentChange() && EanList::fromStored($this->puzzleEan)->isEmpty() === false,
            'Brand code' => $this->hasIdentificationNumberChange()
                && array_diff(BrandCodeList::fromStored($this->originalIdentificationNumber)->codes(), BrandCodeList::fromStored($this->proposedIdentificationNumber)->codes()) !== []
                && BrandCodeList::fromStored($this->puzzleIdentificationNumber)->equals(BrandCodeList::fromStored($this->originalIdentificationNumber)) === false,
            'Artists' => $this->hasArtistsChange() && $this->artistsChangedSinceProposed(),
            // A hidden picture is not shown, so not compared
            'Image' => $this->hasImageChange() && $this->proposesBoxPicture() === false && $this->puzzleImage !== null && $this->puzzleImage !== $this->originalImage,
        ];

        return array_keys(array_filter($changed));
    }
}
