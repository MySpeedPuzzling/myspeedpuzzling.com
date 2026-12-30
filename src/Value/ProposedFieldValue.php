<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a change request proposes for one field, as people read it: the new value - of codes and names only what comes
 * and what goes, the ones the puzzle keeps are no news. Put into words by WaitingSuggestionWords.
 */
readonly final class ProposedFieldValue
{
    /**
     * @param list<string|PuzzleName> $added the value, or each code / name / artist that comes; empty for a photo and for
     *                                       what is only ticked, which have no value of their own
     * @param list<string|PuzzleName> $removed
     */
    public function __construct(
        public PuzzleProposalField $field,
        public array $added,
        public array $removed = [],
    ) {
    }

    /**
     * @param null|string $manufacturerName of the proposed brand
     */
    public static function of(PuzzleProposalField $field, PuzzleProposalChanges $changes, null|string $manufacturerName): self
    {
        return match ($field) {
            PuzzleProposalField::Name => new self($field, [$changes->proposedName ?? '']),
            PuzzleProposalField::NameLanguage => new self($field, [$changes->proposedNameLanguage ?? '']),
            PuzzleProposalField::AlternativeNames => new self(
                $field,
                [...$changes->namesDiff()->added, ...array_column($changes->namesDiff()->changed, 'to')],
                $changes->namesDiff()->removed,
            ),
            PuzzleProposalField::Manufacturer => new self($field, [$manufacturerName ?? '']),
            PuzzleProposalField::PiecesCount => new self($field, [(string) $changes->proposedPiecesCount]),
            PuzzleProposalField::Ean => self::codes(
                $field,
                $changes->addedEans()->display(),
                $changes->removedEans()->display(),
                EanList::fromStored($changes->proposedEan)->display(),
            ),
            PuzzleProposalField::IdentificationNumber => self::codes(
                $field,
                $changes->addedBrandCodes()->display(),
                $changes->removedBrandCodes()->display(),
                BrandCodeList::fromStored($changes->proposedIdentificationNumber)->display(),
            ),
            PuzzleProposalField::Artists => new self($field, $changes->proposedArtists?->names() ?? []),
            PuzzleProposalField::Image, PuzzleProposalField::BoxImage, PuzzleProposalField::BoxImageWrong, PuzzleProposalField::EanAbsent => new self($field, []),
        };
    }

    /**
     * @param list<string> $added
     * @param list<string> $removed
     * @param list<string> $all shown when the codes only change their order
     */
    private static function codes(PuzzleProposalField $field, array $added, array $removed, array $all): self
    {
        return $added === [] && $removed === [] ? new self($field, $all) : new self($field, $added, $removed);
    }
}
