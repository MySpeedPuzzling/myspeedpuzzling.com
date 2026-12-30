<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The one list of what a puzzle change request proposes - a new proposable field is a new case here (and a column
 * pair on PuzzleChangeRequest, a line in PuzzleProposalChanges). The values are the internal API's `selectedFields`.
 *
 * Any number of a player's suggestions may wait for one field (docs/features/puzzle-approvals.md "Several proposals at
 * once"). An automated caller - the internal API - still waits while a pending change request changes the field
 * (locksWhilePending(), PendingProposalLocks::heldForAutomationAmong()); the names it may always propose, they apply as
 * a diff.
 */
enum PuzzleProposalField: string
{
    case Name = 'name';
    case NameLanguage = 'nameLanguage';
    case AlternativeNames = 'alternativeNames';
    case Manufacturer = 'manufacturer';
    case PiecesCount = 'piecesCount';
    case Ean = 'ean';
    case IdentificationNumber = 'identificationNumber';
    case Image = 'image';
    // The picture of the box beside the main one (ProposedPicturePlace::Box) - always a request of its own
    case BoxImage = 'boxImage';
    // "This picture is wrong": the box picture goes away, no new one is sent (PuzzleChangeRequest::$wrongBoxPicture) - always
    // a request of its own too
    case BoxImageWrong = 'boxImageWrong';
    // "The box has no barcode (EAN)" - Puzzle::$eanAbsentConfirmedAt
    case EanAbsent = 'eanAbsent';
    // The puzzle's artists, the whole ordered list (docs/features/artists/README.md "Suggest a change")
    case Artists = 'artists';

    /**
     * Every formPlace(), in the form's order
     */
    public const array FORM_PLACES = ['names', 'manufacturer', 'piecesCount', 'ean', 'identificationNumber', 'artists', 'image', 'boxImage'];

    /**
     * Whether a pending change request changing it keeps the internal API from proposing it too.
     */
    public function locksWhilePending(): bool
    {
        return match ($this) {
            self::Name, self::NameLanguage, self::AlternativeNames => false,
            default => true,
        };
    }

    /**
     * The fields locked together with it: the EAN and "no barcode on the box" say the opposite of each other, so a
     * pending proposal of either keeps the internal API from proposing both.
     *
     * @return list<self>
     */
    public function lockedTogether(): array
    {
        return match ($this) {
            self::Ean, self::EanAbsent => [self::Ean, self::EanAbsent],
            default => [$this],
        };
    }

    /**
     * @return list<self>
     */
    public static function lockable(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $field): bool => $field->locksWhilePending()));
    }

    /**
     * Where "Suggest a change" shows what waits for it (puzzle-report/_waiting_values.html.twig): the names are one part
     * of the form, and so are the EAN and "the box has no barcode".
     *
     * @return 'names'|'manufacturer'|'piecesCount'|'ean'|'identificationNumber'|'artists'|'image'|'boxImage'
     */
    public function formPlace(): string
    {
        return match ($this) {
            self::Name, self::NameLanguage, self::AlternativeNames => 'names',
            self::Manufacturer => 'manufacturer',
            self::PiecesCount => 'piecesCount',
            self::Ean, self::EanAbsent => 'ean',
            self::IdentificationNumber => 'identificationNumber',
            self::Artists => 'artists',
            self::Image => 'image',
            self::BoxImage, self::BoxImageWrong => 'boxImage',
        };
    }

    /**
     * The field's label in the player's form (translation key).
     */
    public function formLabel(): string
    {
        return match ($this) {
            self::Name => 'puzzle_names.main_title',
            self::NameLanguage => 'puzzle_names.language',
            self::AlternativeNames => 'puzzle_names.other_names',
            self::Manufacturer => 'puzzle_report.form.brand',
            self::PiecesCount => 'puzzle_report.form.pieces_count',
            self::Ean => 'puzzle_report.form.ean',
            self::IdentificationNumber => 'puzzle_report.form.identification_number',
            self::Image => 'puzzle_report.form.photo',
            self::BoxImage => 'puzzle_report.form.box_photo',
            self::BoxImageWrong => 'puzzle_report.form.box_wrong',
            self::EanAbsent => 'puzzle_report.form.ean_absent',
            self::Artists => 'puzzle_report.form.artists',
        };
    }
}
