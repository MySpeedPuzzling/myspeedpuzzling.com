<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which fields a change request really changes: its proposed value differs from its own original (the puzzle when it
 * was filed). A change request stores a whole snapshot - the name, the brand and the pieces always, older ones the codes
 * too, changed or not - so "proposed" alone says nothing: a field it left as it was is no change, and approving it must
 * keep the puzzle's value of now (another proposal may have changed it since).
 *
 * The one rule for what waits (GetPendingPuzzleProposals::locks()), for a suggestion that waits already
 * (alreadyWaiting()), the approval (ApprovePuzzleChangeRequestHandler), the
 * "already applied" check (PuzzleChangeRequest::nothingLeftToApply()) and the review pages (PuzzleChangeRequestOverview).
 */
readonly final class PuzzleProposalChanges
{
    public function __construct(
        public null|string $proposedName,
        public string $originalName,
        public null|string $proposedManufacturerId,
        public null|string $originalManufacturerId,
        public null|int $proposedPiecesCount,
        public int $originalPiecesCount,
        public null|string $proposedEan,
        public null|string $originalEan,
        public null|string $proposedIdentificationNumber,
        public null|string $originalIdentificationNumber,
        public null|string $proposedImage,
        public ProposedPicturePlace $proposedImagePlace,
        // Only that it says so - which picture it means is compared on the server (OutdatedPuzzleRequests)
        public bool $saysBoxPictureWrong,
        public null|PuzzleNames $proposedAlternativeNames,
        public null|PuzzleNames $originalAlternativeNames,
        public null|string $proposedNameLanguage,
        public null|string $originalNameLanguage,
        public null|bool $proposedEanAbsent,
        public bool $originalEanAbsent,
        // Null = the artists are not proposed; compared as ordered lists (ChangeRequestArtists::equals())
        public null|ChangeRequestArtists $proposedArtists,
        public null|ChangeRequestArtists $originalArtists,
    ) {
    }

    public function changes(PuzzleProposalField $field): bool
    {
        return match ($field) {
            PuzzleProposalField::Name => $this->proposedName !== null && $this->proposedName !== $this->originalName,
            // Proposed only together with the other names
            PuzzleProposalField::NameLanguage => $this->proposedAlternativeNames !== null
                && $this->proposedNameLanguage !== $this->originalNameLanguage,
            PuzzleProposalField::AlternativeNames => $this->proposedAlternativeNames !== null
                && $this->proposedAlternativeNames->diff($this->originalAlternativeNames ?? new PuzzleNames())->isEmpty() === false,
            PuzzleProposalField::Manufacturer => $this->proposedManufacturerId !== null
                && strtolower($this->proposedManufacturerId) !== strtolower($this->originalManufacturerId ?? ''),
            PuzzleProposalField::PiecesCount => $this->proposedPiecesCount !== null
                && $this->proposedPiecesCount !== $this->originalPiecesCount,
            // Compared as lists: older requests hold whatever the form had, formatted differently or not changed at all
            PuzzleProposalField::Ean => $this->proposedEan !== null
                && EanList::fromStored($this->proposedEan)->equals(EanList::fromStored($this->originalEan)) === false,
            PuzzleProposalField::IdentificationNumber => $this->proposedIdentificationNumber !== null
                && BrandCodeList::fromStored($this->proposedIdentificationNumber)->equals(BrandCodeList::fromStored($this->originalIdentificationNumber)) === false,
            PuzzleProposalField::Image => $this->proposedImage !== null && $this->proposedImagePlace === ProposedPicturePlace::Main,
            PuzzleProposalField::BoxImage => $this->proposedImage !== null && $this->proposedImagePlace === ProposedPicturePlace::Box,
            PuzzleProposalField::BoxImageWrong => $this->saysBoxPictureWrong,
            PuzzleProposalField::EanAbsent => $this->proposedEanAbsent === true && $this->originalEanAbsent === false,
            PuzzleProposalField::Artists => $this->proposedArtists !== null
                && $this->proposedArtists->equals($this->originalArtists ?? new ChangeRequestArtists()) === false,
        };
    }

    /**
     * @return list<PuzzleProposalField>
     */
    public function changedFields(): array
    {
        return array_values(array_filter(PuzzleProposalField::cases(), $this->changes(...)));
    }

    /**
     * The fields it changes in a way that waits for a moderator already: the same value, and of codes and names every one
     * it adds or takes away is added or taken away by a waiting request - each compared with its own original, so
     * "A, B" suggested for a puzzle with A is the same as "B" added to it later. A photo is never the same. The names
     * belong together: with one of them new, all of them are sent.
     *
     * @param array<self> $waiting
     *
     * @return list<PuzzleProposalField>
     */
    public function alreadyWaiting(array $waiting): array
    {
        $changed = $this->changedFields();
        $repeated = array_values(array_filter($changed, fn (PuzzleProposalField $field): bool => $this->waitsAlready($field, $waiting)));
        $isName = static fn (PuzzleProposalField $field): bool => $field->formPlace() === PuzzleProposalField::Name->formPlace();

        if (count(array_filter($repeated, $isName)) === count(array_filter($changed, $isName))) {
            return $repeated;
        }

        return array_values(array_filter($repeated, static fn (PuzzleProposalField $field): bool => $isName($field) === false));
    }

    /**
     * What it does to the other names - empty when it proposes none.
     */
    public function namesDiff(): PuzzleNamesDiff
    {
        return $this->proposedAlternativeNames?->diff($this->originalAlternativeNames ?? new PuzzleNames()) ?? new PuzzleNamesDiff([], [], []);
    }

    public function addedEans(): EanList
    {
        return $this->changes(PuzzleProposalField::Ean)
            ? EanList::fromStored($this->proposedEan)->without(EanList::fromStored($this->originalEan))
            : EanList::fromStored(null);
    }

    public function removedEans(): EanList
    {
        return $this->changes(PuzzleProposalField::Ean)
            ? EanList::fromStored($this->originalEan)->without(EanList::fromStored($this->proposedEan))
            : EanList::fromStored(null);
    }

    public function addedBrandCodes(): BrandCodeList
    {
        return $this->changes(PuzzleProposalField::IdentificationNumber)
            ? BrandCodeList::fromStored($this->proposedIdentificationNumber)->without(BrandCodeList::fromStored($this->originalIdentificationNumber))
            : BrandCodeList::fromStored(null);
    }

    public function removedBrandCodes(): BrandCodeList
    {
        return $this->changes(PuzzleProposalField::IdentificationNumber)
            ? BrandCodeList::fromStored($this->originalIdentificationNumber)->without(BrandCodeList::fromStored($this->proposedIdentificationNumber))
            : BrandCodeList::fromStored(null);
    }

    /**
     * @param array<self> $waiting
     */
    private function waitsAlready(PuzzleProposalField $field, array $waiting): bool
    {
        $waiting = array_filter($waiting, static fn (self $other): bool => $other->changes($field));

        return $waiting !== [] && match ($field) {
            PuzzleProposalField::Image, PuzzleProposalField::BoxImage => false,
            // One about a picture the puzzle no longer has is closed with the change (OutdatedPuzzleRequests)
            PuzzleProposalField::EanAbsent, PuzzleProposalField::BoxImageWrong => true,
            PuzzleProposalField::Name => array_any($waiting, fn (self $other): bool => $other->proposedName === $this->proposedName),
            PuzzleProposalField::NameLanguage => array_any($waiting, fn (self $other): bool => $other->proposedNameLanguage === $this->proposedNameLanguage),
            PuzzleProposalField::Manufacturer => array_any($waiting, fn (self $other): bool => strtolower($other->proposedManufacturerId ?? '') === strtolower($this->proposedManufacturerId ?? '')),
            PuzzleProposalField::PiecesCount => array_any($waiting, fn (self $other): bool => $other->proposedPiecesCount === $this->proposedPiecesCount),
            PuzzleProposalField::Artists => array_any($waiting, fn (self $other): bool => $this->proposedArtists !== null && $other->proposedArtists?->equals($this->proposedArtists) === true),
            PuzzleProposalField::Ean => $this->eansWait($waiting),
            PuzzleProposalField::IdentificationNumber => $this->brandCodesWait($waiting),
            PuzzleProposalField::AlternativeNames => $this->namesWait($waiting),
        };
    }

    /**
     * @param array<self> $waiting
     */
    private function eansWait(array $waiting): bool
    {
        $added = $this->addedEans();
        $removed = $this->removedEans();

        // Only another order
        if ($added->isEmpty() && $removed->isEmpty()) {
            return array_any($waiting, fn (self $other): bool => EanList::fromStored($other->proposedEan)->equals(EanList::fromStored($this->proposedEan)));
        }

        foreach ($waiting as $other) {
            $added = $added->without($other->addedEans());
            $removed = $removed->without($other->removedEans());
        }

        return $added->isEmpty() && $removed->isEmpty();
    }

    /**
     * @param array<self> $waiting
     */
    private function brandCodesWait(array $waiting): bool
    {
        $added = $this->addedBrandCodes();
        $removed = $this->removedBrandCodes();

        if ($added->isEmpty() && $removed->isEmpty()) {
            return array_any($waiting, fn (self $other): bool => BrandCodeList::fromStored($other->proposedIdentificationNumber)->equals(BrandCodeList::fromStored($this->proposedIdentificationNumber)));
        }

        foreach ($waiting as $other) {
            $added = $added->without($other->addedBrandCodes());
            $removed = $removed->without($other->removedBrandCodes());
        }

        return $added->isEmpty() && $removed->isEmpty();
    }

    /**
     * @param array<self> $waiting
     */
    private function namesWait(array $waiting): bool
    {
        $added = [];
        $removed = [];

        foreach ($waiting as $other) {
            $diff = $other->namesDiff();
            array_push($added, ...$diff->added, ...array_column($diff->changed, 'to'));
            array_push($removed, ...$diff->removed, ...array_column($diff->changed, 'from'));
        }

        $mine = $this->namesDiff();
        $isAmong = static fn (PuzzleName $name, array $names): bool => in_array($name, $names, false);

        return array_all([...$mine->added, ...array_column($mine->changed, 'to')], static fn (PuzzleName $name): bool => $isAmong($name, $added))
            && array_all([...$mine->removed, ...array_column($mine->changed, 'from')], static fn (PuzzleName $name): bool => $isAmong($name, $removed));
    }
}
