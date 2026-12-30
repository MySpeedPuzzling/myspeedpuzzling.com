<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\PuzzleRecord;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PictureTurn;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Positive;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[Callback('validateEan')]
final class ProposePuzzleChangesFormData
{
    use PuzzleCodesFields;

    // Every name - the main title, its language and the other names (the names editor)
    #[Valid]
    public PuzzleNamesFormData $names;

    // The record the form was loaded with (PuzzleRecordVersion) - a hidden field; the proposal is filed against it
    public null|string $recordVersion = null;

    // A brand id, or a typed brand name (ManufacturerResolver) - '' = no brand
    #[Length(max: 255)]
    public string $brand = '';

    #[NotBlank]
    #[Positive]
    #[Range(notInRangeMessage: 'organizer_form.number_range', min: 10, max: 99999)]
    public int $piecesCount = 0;

    #[Image(
        maxSize: '20M',
        mimeTypes: ['image/jpeg', 'image/png', 'image/webp'],
        mimeTypesMessage: 'Please upload a valid image (JPEG, PNG, or WebP, up to 20 MB).'
    )]
    public null|UploadedFile $photo = null;

    // A picture of the box beside the main one - a suggestion of its own (SubmitPuzzleChangeRequest::$proposedBoxPhoto)
    #[Image(
        maxSize: '20M',
        mimeTypes: ['image/jpeg', 'image/png', 'image/webp'],
        mimeTypesMessage: 'Please upload a valid image (JPEG, PNG, or WebP, up to 20 MB).'
    )]
    public null|UploadedFile $boxPhoto = null;

    // "This picture is wrong" ticked: the box picture the player saw (BoxPictureNow::fingerprint()). A new one goes before it
    public null|string $wrongBoxPicture = null;

    // The current picture turned, in degrees (PictureTurn) - a hidden field, '' or null = as it is
    public null|string $pictureTurn = null;

    /**
     * The artists in order - ids, or ArtistChoices::NEW_PREFIX + a typed name (ArtistPickerType). Optional: the form
     * opens with the puzzle's, an empty picker proposes "no artist" only when the puzzle has some. Null = the form had
     * no artists field (ArtistPickerType::addShownMarker()) or it was locked - not proposed.
     *
     * @var null|list<string>
     */
    public null|array $artists = null;

    public function __construct()
    {
        $this->names = new PuzzleNamesFormData();
    }

    /**
     * The form as it opens: the puzzle as it is - every name with its language (the record), brand, pieces, codes.
     */
    public static function forPuzzle(PuzzleRecord $record, PuzzleOverview $puzzle): self
    {
        $data = new self();
        $data->names = PuzzleNamesFormData::fromNames($record->name, $record->nameLanguage, $record->alternativeNames);
        $data->recordVersion = $record->recordVersion();
        $data->brand = $puzzle->manufacturerId;
        $data->piecesCount = $puzzle->piecesCount;
        $data->loadPuzzleCodes($puzzle->puzzleEan, $puzzle->puzzleIdentificationNumber);
        // From the record - the puzzle page's overview masks a secret puzzle's artists
        $data->artists = $record->artists->ids();

        return $data;
    }

    /**
     * How the current picture is proposed to be turned - a new photo replaces it, so there is nothing to turn then.
     */
    public function turnOfCurrentPicture(): null|PictureTurn
    {
        return $this->photo === null ? PictureTurn::fromForm($this->pictureTurn) : null;
    }

    public function validateEan(ExecutionContextInterface $context): void
    {
        $this->validateCodes($context);

        // "The box has no barcode" is offered only while the puzzle has no EAN - a puzzle with one is no such box
        if ($this->eanAbsent && $this->eanList()->isEmpty() && EanList::fromStored($this->currentEan)->isEmpty() === false) {
            $context->buildViolation('puzzle_report.form.ean_absent_with_ean')
                ->setTranslationDomain('messages')
                ->atPath('eanAbsent')
                ->addViolation();
        }
    }

    /**
     * The puzzle's codes as it has them now, in the inputs.
     */
    public function loadPuzzleCodes(null|string $ean, null|string $identificationNumber): void
    {
        $this->loadCodes($ean, $identificationNumber, currentEan: $ean);
    }
}
