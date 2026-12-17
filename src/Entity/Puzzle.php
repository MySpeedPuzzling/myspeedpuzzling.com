<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\OrderBy;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\LanguageTag;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSearchKeys;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;

#[Entity]
#[Index(columns: ['pieces_count'])]
#[Index(columns: ['identification_number'])]
#[Index(columns: ['ean'])]
class Puzzle
{
    // A picture is rarely by more than one or two people - a longer list is a mistake (docs/features/artists/README.md)
    public const int MAX_ARTISTS = 5;

    /**
     * The other names, in order: [{name, language}] - read them as alternativeNames(), change them with changeNames()
     *
     * @var list<array{name: string, language: null|string}>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, options: ['default' => '[]'])]
    public array $alternativeNames = [];

    // BCP 47 language of the main title when it is not English (a brand selling in one language only), null = English or not known
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, nullable: true)]
    public null|string $nameLanguage = null;

    // The last change of any name (sitemap lastmod) - null until the first change after the puzzle was added
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $namesChangedAt = null;

    // PuzzleSearchKeys::names() of the names - maintained here, never written by SQL
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::TEXT, nullable: true)]
    public null|string $searchNames = null;

    // PuzzleSearchKeys::apostropheNames() of the names (null when none holds an apostrophe) - ranking only, maintained here
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::TEXT, nullable: true)]
    public null|string $searchNamesApostrophes = null;

    // PuzzleSearchKeys::looseNames() of the names (null when none holds punctuation) - maintained here
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::TEXT, nullable: true)]
    public null|string $searchNamesLoose = null;

    // PuzzleSearchKeys::codes() of the EAN and brand code - maintained here, never written by SQL
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::TEXT, nullable: true)]
    public null|string $searchCodes = null;

    // The brand codes, BrandCodeList::toStored() - read them as brandCodes(), change them with updateProductIdentifiers()
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $identificationNumber = null;

    // The barcodes, EanList::toStored() - read them as eans(), change them with updateProductIdentifiers()
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $ean = null;

    // A moderator confirmed the box carries no barcode at all (World Series puzzles, small makers, older prints) - set
    // and cleared with confirmEanAbsent(); any EAN stored clears it (updateProductIdentifiers()). Null = not confirmed,
    // the puzzle may just lack its EAN in the catalogue. Who confirmed it is in puzzle_moderation_decision
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $eanAbsentConfirmedAt = null;

    // A moderator looked at the picture the image pipeline marks as maybe not the puzzle's ("Check the picture",
    // docs/features/puzzles-needing-improvement.md) and found it fine: the PuzzleImageFingerprint of that picture, set
    // by confirmPictureShowsPuzzle(). Another picture has another fingerprint, so the confirmation is for this one only.
    // Who confirmed it is in puzzle_moderation_decision
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: PuzzleImageFingerprint::LENGTH, nullable: true)]
    public null|string $pictureConfirmedFingerprint = null;

    // The same for "Low resolution" / "Small in the photo": a moderator found this picture good enough although the
    // image pipeline measured it as too small (it can take a book or a screen inside the artwork for the artwork).
    // Set by confirmPictureResolution(), a claim of its own - a picture that shows the puzzle may still be too small
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: PuzzleImageFingerprint::LENGTH, nullable: true)]
    public null|string $pictureResolutionConfirmedFingerprint = null;

    /**
     * What the picture's file carried when it was uploaded, UploadedImageMetadata::toArray() - read it as
     * imageUploadMetadata(). Null when not known: pictures stored before it was recorded (2026-10), an unreadable file,
     * or none. Changes only together with the image (useImage(), takeImageOf(), correctNewlyAdded()); a renamed object
     * (moveImageTo()) is the same picture and keeps it (docs/features/upload-image-metadata.md)
     *
     * @var null|array<string, mixed>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, nullable: true)]
    public null|array $imageUploadMetadata = null;

    /**
     * The artists of the picture, in order (docs/features/artists/README.md) - read them as artists(), change them
     * with changeArtists(). Loaded only when read; a removed puzzle takes its rows along (orphan removal, and the
     * foreign key cascades for a puzzle deleted by SQL).
     *
     * @var Collection<int, PuzzleArtist>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[OneToMany(targetEntity: PuzzleArtist::class, mappedBy: 'puzzle', cascade: ['persist'], orphanRemoval: true)]
    #[OrderBy(['position' => 'ASC'])]
    private Collection $puzzleArtists;

    /**
     * @throws InvalidPuzzleValues
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Column]
        public int $piecesCount,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public string $name,
        #[Column]
        public bool $approved,
        // Changed through useImage() / takeImageOf() / moveImageTo(), which keep imageUploadMetadata with it
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|string $image = null,
        #[Column(nullable: true)]
        public null|float $imageRatio = null,
        #[ManyToOne]
        public null|Manufacturer $manufacturer = null,
        PuzzleNames $alternativeNames = new PuzzleNames(),
        #[Immutable]
        #[ManyToOne]
        public null|Player $addedByUser = null,
        #[Immutable]
        #[Column(nullable: true)]
        public null|DateTimeImmutable $addedAt = null,
        null|BrandCodeList $brandCodes = null,
        null|EanList $eans = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public bool $isAvailable = false,
        #[Column(nullable: true)]
        public null|DateTimeImmutable $hideImageUntil = null,
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $hideUntil = null,
        // Who approved the puzzle in the approval queue, and when. Both stay null for
        // puzzles approved before the queue existed (by SQL) or added approved.
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $approvedAt = null,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'SET NULL')]
        public null|Player $approvedBy = null,
        null|string $nameLanguage = null,
        null|UploadedImageMetadata $imageUploadMetadata = null,
    ) {
        $this->puzzleArtists = new ArrayCollection();
        $this->imageUploadMetadata = $image !== null ? $imageUploadMetadata?->toArray() : null;
        $this->applyNames($name, $nameLanguage, $alternativeNames);
        $this->updateProductIdentifiers($eans ?? EanList::fromStored(null), $brandCodes ?? BrandCodeList::fromStored(null));
    }

    public function alternativeNames(): PuzzleNames
    {
        return PuzzleNames::fromArray($this->alternativeNames);
    }

    public function eans(): EanList
    {
        return EanList::fromStored($this->ean);
    }

    public function brandCodes(): BrandCodeList
    {
        return BrandCodeList::fromStored($this->identificationNumber);
    }

    /**
     * @return list<Artist>
     */
    public function artists(): array
    {
        $rows = $this->puzzleArtists->toArray();
        usort($rows, static fn (PuzzleArtist $a, PuzzleArtist $b): int => $a->position <=> $b->position);

        return array_map(static fn (PuzzleArtist $row): Artist => $row->artist, $rows);
    }

    /**
     * @return list<string> The artists' ids in order, lower case - what the record version and the snapshots hold
     */
    public function artistIds(): array
    {
        return array_map(static fn (Artist $artist): string => strtolower($artist->id->toString()), $this->artists());
    }

    /**
     * The only way a puzzle's artists change: the list as it should be, in order - at most MAX_ARTISTS, each once.
     * Rows of artists that stay are kept and only moved (the key is puzzle + artist: removing and adding the same
     * pair in one flush would insert before it deletes), rows of artists that left are removed, new ones added.
     *
     * @param list<Artist> $artists
     *
     * @throws InvalidPuzzleValues More than MAX_ARTISTS - nothing is changed then
     */
    public function changeArtists(array $artists): void
    {
        $unique = [];

        foreach ($artists as $artist) {
            $unique[strtolower($artist->id->toString())] = $artist;
        }

        if (count($unique) > self::MAX_ARTISTS) {
            throw new InvalidPuzzleValues(sprintf('A puzzle can have at most %d artists.', self::MAX_ARTISTS));
        }

        $positions = array_flip(array_keys($unique));

        foreach ($this->puzzleArtists->toArray() as $row) {
            $key = strtolower($row->artist->id->toString());

            if (array_key_exists($key, $positions) === false) {
                $this->puzzleArtists->removeElement($row);

                continue;
            }

            if ($row->position !== $positions[$key]) {
                $row->moveTo($positions[$key]);
            }

            unset($unique[$key]);
        }

        foreach ($unique as $key => $artist) {
            $this->puzzleArtists->add(new PuzzleArtist($this, $artist, $positions[$key]));
        }
    }

    public function isEanAbsent(): bool
    {
        return $this->eanAbsentConfirmedAt !== null;
    }

    /**
     * Whether the box carries no barcode at all - confirmed by a moderator (a proposal approved, a direct edit). Only
     * a puzzle without an EAN can be confirmed; a confirmation already given keeps its date.
     *
     * @throws InvalidPuzzleValues The puzzle has an EAN - a box with a barcode
     */
    public function confirmEanAbsent(bool $absent, DateTimeImmutable $now): void
    {
        if ($absent === false) {
            $this->eanAbsentConfirmedAt = null;

            return;
        }

        if ($this->eans()->isEmpty() === false) {
            throw new InvalidPuzzleValues('A puzzle with an EAN cannot be marked as having no barcode on the box.');
        }

        $this->eanAbsentConfirmedAt ??= $now;
    }

    /**
     * A moderator says the puzzle's current picture does show the puzzle - the image pipeline's "maybe not the
     * puzzle's picture" mark no longer lists it, until the picture changes.
     *
     * @throws InvalidPuzzleValues The puzzle has no picture
     */
    public function confirmPictureShowsPuzzle(): void
    {
        if ($this->image === null) {
            throw new InvalidPuzzleValues('A puzzle without a picture has no picture to confirm.');
        }

        $this->pictureConfirmedFingerprint = PuzzleImageFingerprint::of($this->image);
    }

    /**
     * A moderator found the picture big enough ("Picture is fine" on a "Low resolution" / "Small in the photo" row): the
     * mark no longer lists it, until the picture changes.
     *
     * @throws InvalidPuzzleValues The puzzle has no picture
     */
    public function confirmPictureResolution(): void
    {
        if ($this->image === null) {
            throw new InvalidPuzzleValues('A puzzle without a picture has no picture to confirm.');
        }

        $this->pictureResolutionConfirmedFingerprint = PuzzleImageFingerprint::of($this->image);
    }

    public function imageUploadMetadata(): null|UploadedImageMetadata
    {
        return UploadedImageMetadata::fromArray($this->imageUploadMetadata);
    }

    /**
     * A new picture: its object path, ratio and what its file carried when uploaded (null = not known).
     */
    public function useImage(string $path, null|float $ratio, null|UploadedImageMetadata $uploadMetadata): void
    {
        $this->image = $path;
        $this->imageRatio = $ratio;
        $this->imageUploadMetadata = $uploadMetadata?->toArray();
    }

    /**
     * Another puzzle's picture becomes this one's (a merge) - the very same object, so what is known about it comes along.
     */
    public function takeImageOf(self $other): void
    {
        $this->image = $other->image;
        $this->imageRatio = $other->imageRatio;
        $this->imageUploadMetadata = $other->image !== null ? $other->imageUploadMetadata : null;
    }

    /**
     * The only way names change. Names are cleaned (PuzzleNames::cleanName()), other names folding equal to the main
     * title or to each other are dropped (PuzzleNames::cleanedFor()), languages normalised. The number of other names
     * is not capped here - a merge collects them and must not fail; form-driven writers check
     * PuzzleNames::assertFormLimits() first. `namesChangedAt` moves only when something really changed.
     *
     * @throws InvalidPuzzleValues An empty main title or one longer than 255 characters - nothing is changed then
     */
    public function changeNames(
        string $name,
        null|string $nameLanguage,
        PuzzleNames $alternatives,
        DateTimeImmutable $now,
    ): void {
        $before = [$this->name, $this->nameLanguage, $this->alternativeNames];

        $this->applyNames($name, $nameLanguage, $alternatives);

        if ($before !== [$this->name, $this->nameLanguage, $this->alternativeNames]) {
            $this->namesChangedAt = $now;
        }
    }

    /**
     * The search keys built again from the names and codes as they are - after SearchText::VERSION changed
     * (myspeedpuzzling:rebuild-puzzle-search-keys). Nothing else changes.
     */
    public function refreshSearchKeys(): void
    {
        $this->searchNames = PuzzleSearchKeys::names($this->name, $this->alternativeNames());
        $this->searchNamesApostrophes = PuzzleSearchKeys::apostropheNames($this->name, $this->alternativeNames());
        $this->searchNamesLoose = PuzzleSearchKeys::looseNames($this->name, $this->alternativeNames());
        $this->searchCodes = PuzzleSearchKeys::codes($this->ean, $this->identificationNumber);
    }

    /**
     * A puzzle a competition keeps secret stays hidden on the whole site until its rounds reveal it - SecretPuzzleHides
     * keeps these dates equal to the latest reveal of those rounds. $hiddenUntil hides the puzzle itself (null = its
     * name may be public, "image only"), $imageHiddenUntil its picture and codes (the picture date also keeps the
     * detail page out of search engines).
     */
    public function keepSecretUntil(null|DateTimeImmutable $hiddenUntil, DateTimeImmutable $imageHiddenUntil): void
    {
        $this->hideUntil = $hiddenUntil;
        $this->hideImageUntil = $imageHiddenUntil;
    }

    /**
     * The image object moved to another name (a secret puzzle's guessable name replaced by a random one) - the picture
     * itself is the same.
     */
    public function moveImageTo(string $newPath): void
    {
        $this->image = $newPath;
    }

    /**
     * A new puzzle saved with "Don't show this result yet" (docs/features/hidden-results.md §18) while its hidden result
     * waits: secret until that result is shown - no date can pass before it (the far future, as a manual reveal).
     */
    public function keepSecretForHiddenResult(): void
    {
        $sentinel = new DateTimeImmutable(CompetitionRoundPuzzle::HIDDEN_UNTIL_REVEALED);
        $this->hideUntil = $sentinel;
        $this->hideImageUntil = $sentinel;
    }

    /**
     * Whether the dates are the ones keepSecretForHiddenResult() set - a round's reveal written since is not its own.
     */
    public function isKeptSecretForHiddenResult(): bool
    {
        $sentinel = new DateTimeImmutable(CompetitionRoundPuzzle::HIDDEN_UNTIL_REVEALED);

        return $this->hideUntil == $sentinel && $this->hideImageUntil == $sentinel;
    }

    /**
     * Its hidden result is shown: the puzzle comes out with it (only the dates keepSecretForHiddenResult() set - a
     * round keeping it secret meanwhile re-syncs its own afterwards, SecretPuzzleHides).
     */
    public function revealWithHiddenResult(): void
    {
        if ($this->isKeptSecretForHiddenResult()) {
            $this->hideUntil = null;
            $this->hideImageUntil = null;
        }
    }

    /**
     * The date a puzzle created secret with "Don't show this result yet" gets in its insert (§18) - the latest moment a
     * hidden result may have from its creation + 1 day.
     */
    public static function secretUntilWhenCreatedWithHiddenResult(DateTimeImmutable $now): DateTimeImmutable
    {
        return HiddenUntil::latestAllowed($now)->modify('+1 day');
    }

    /**
     * Still exactly as AddPuzzle created it secret for a hidden result (§18) - a competition's dates never match, so a
     * form's resend can never touch a competition puzzle that looks the same (unapproved, hidden, no round row).
     */
    public function isSecretAsCreatedWithHiddenResult(): bool
    {
        if ($this->addedAt === null || $this->hideUntil === null || $this->hideImageUntil === null) {
            return false;
        }

        $created = self::secretUntilWhenCreatedWithHiddenResult($this->addedAt);

        return $this->hideUntil == $created && $this->hideImageUntil == $created;
    }

    /**
     * Created secret by a "Don't show this result yet" form whose save was refused, and the corrected form now saves
     * the result normally (§18): it becomes the public new puzzle the form asks for - AddPuzzleHandler checks that no
     * round and no waiting hidden result keeps it.
     */
    public function stopKeepingSecretForRefusedHiddenResult(): void
    {
        $this->hideUntil = null;
        $this->hideImageUntil = null;
    }

    /**
     * Its hidden result was deleted (§18 "secret to its date"): the far future becomes a real date - a later date
     * never shortened, a round's reveal never touched.
     */
    public function keepSecretAfterHiddenResultUntil(DateTimeImmutable $until): void
    {
        if ($this->isKeptSecretForHiddenResult()) {
            $this->hideUntil = $until;
            $this->hideImageUntil = $until;
        }
    }

    public function isHiddenAt(DateTimeImmutable $now): bool
    {
        return $this->hideUntil !== null && $this->hideUntil > $now;
    }

    public function isImageHiddenAt(DateTimeImmutable $now): bool
    {
        return ($this->hideImageUntil !== null && $this->hideImageUntil > $now) || $this->isHiddenAt($now);
    }

    public function approve(Player $approvedBy, DateTimeImmutable $approvedAt): void
    {
        $this->approved = true;
        $this->approvedBy = $approvedBy;
        $this->approvedAt = $approvedAt;
    }

    /**
     * The add form sent again after the result in it was refused (e.g. a mistyped piece count made the time
     * impossible): the player who just added the puzzle corrects it. AddPuzzleHandler allows it only while the
     * puzzle is unapproved and nothing uses it yet (docs/features/duplicate-results.md, Layer 1).
     */
    public function correctNewlyAdded(
        string $name,
        PuzzleNames $alternativeNames,
        int $piecesCount,
        Manufacturer $manufacturer,
        string $image,
        null|float $imageRatio,
        EanList $eans,
        BrandCodeList $brandCodes,
        DateTimeImmutable $now,
        null|UploadedImageMetadata $imageUploadMetadata = null,
        null|string $nameLanguage = null,
    ): void {
        $this->changeNames($name, $nameLanguage, $alternativeNames, $now);
        $this->piecesCount = $piecesCount;
        $this->manufacturer = $manufacturer;
        $this->useImage($image, $imageRatio, $imageUploadMetadata);
        $this->updateProductIdentifiers($eans, $brandCodes);
    }

    /**
     * How codes change: a list that differs from the stored one is stored in its canonical form (EanList::toStored(),
     * BrandCodeList::toStored()), and the code search key is built again. A list with the same codes in the same order
     * keeps its stored value as it is - a writer passing the codes on unchanged (a name suggestion, a field not
     * approved) never rewrites them, nor leaves a change in the puzzle's history.
     */
    public function updateProductIdentifiers(EanList $eans, BrandCodeList $brandCodes): void
    {
        if ($this->eans()->equals($eans) === false) {
            $this->ean = $eans->toStored();
        }

        // A barcode found on the box (a newer print, a scan, a proposal, an edit): "no barcode on the box" is over
        if ($this->eans()->isEmpty() === false) {
            $this->eanAbsentConfirmedAt = null;
        }

        if ($this->brandCodes()->equals($brandCodes) === false) {
            $this->identificationNumber = $brandCodes->toStored();
        }

        $this->searchCodes = PuzzleSearchKeys::codes($this->ean, $this->identificationNumber);
    }

    /**
     * myspeedpuzzling:canonicalize-puzzle-codes: the stored lists written in their canonical form - only when that is
     * a format-only change (PuzzleCodesCleanup decides), which keeps the code search key as it is.
     */
    public function canonicalizeProductIdentifiers(bool $eans, bool $brandCodes): void
    {
        if ($eans) {
            $this->ean = $this->eans()->toStored();
        }

        if ($brandCodes) {
            $this->identificationNumber = $this->brandCodes()->toStored();
        }

        $this->searchCodes = PuzzleSearchKeys::codes($this->ean, $this->identificationNumber);
    }

    /**
     * Validates first, then writes the names and the name search key.
     *
     * @throws InvalidPuzzleValues
     */
    private function applyNames(string $name, null|string $nameLanguage, PuzzleNames $alternatives): void
    {
        $name = PuzzleNames::cleanName($name);

        if ($name === '') {
            throw new InvalidPuzzleValues('The puzzle needs a name.');
        }

        if (mb_strlen($name) > PuzzleNames::MAX_NAME_LENGTH) {
            throw new InvalidPuzzleValues(sprintf('The name can be at most %d characters long.', PuzzleNames::MAX_NAME_LENGTH));
        }

        $alternatives = $alternatives->cleanedFor($name);

        $this->name = $name;
        // Null = English or not known - English is never stored
        $this->nameLanguage = LanguageTag::ofMainTitle($nameLanguage);
        $this->alternativeNames = $alternatives->toArray();
        $this->searchNames = PuzzleSearchKeys::names($name, $alternatives);
        $this->searchNamesApostrophes = PuzzleSearchKeys::apostropheNames($name, $alternatives);
        $this->searchNamesLoose = PuzzleSearchKeys::looseNames($name, $alternatives);
    }
}
