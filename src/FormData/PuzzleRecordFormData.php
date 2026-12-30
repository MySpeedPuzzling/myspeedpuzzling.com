<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Results\PuzzleChangeRequestOverview;
use SpeedPuzzling\Web\Results\PuzzleRecord;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\BoxPictureChange;
use SpeedPuzzling\Web\Value\BoxPictureChoice;
use SpeedPuzzling\Web\Value\PictureAnswer;
use SpeedPuzzling\Web\Value\PuzzleImageChoice;
use SpeedPuzzling\Web\Value\PuzzleRecordValues;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Positive;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A puzzle's whole catalogue record, every field editable - the review of a change request and a
 * moderator's direct edit. Every name in the names editor.
 */
#[Callback('validate')]
final class PuzzleRecordFormData
{
    use PuzzleCodesFields;

    #[Valid]
    public PuzzleNamesFormData $names;

    // The record the form was loaded with (PuzzleRecordVersion) - a hidden field
    public null|string $recordVersion = null;

    #[NotBlank]
    public null|string $manufacturerId = null;

    #[NotBlank]
    #[Positive]
    public null|int $piecesCount = null;

    // What a change request's picture becomes - an uploaded photo is the main picture instead (the name FormPhotoStash knows)
    public PictureAnswer $image = PictureAnswer::Keep;

    public null|UploadedFile $puzzlePhoto = null;

    // The picture of the box beside the main one (docs/features/puzzle-pictures.md): Keep or Remove - an uploaded photo is
    // used instead of either
    public BoxPictureChoice $boxPicture = BoxPictureChoice::Keep;

    public null|UploadedFile $boxPhoto = null;

    // The box picture the page showed, '' for none (BoxPictureChange::$shown) - a hidden field, of both forms
    public null|string $boxPictureShown = null;

    // Why - kept in the puzzle's history
    #[Length(max: 2000)]
    public null|string $note = null;

    /**
     * The artists in order - ids, or ArtistChoices::NEW_PREFIX + a typed name (ArtistPickerType). Null while the form
     * has no artists field: the puzzle keeps its artists.
     *
     * @var null|list<string>
     */
    public null|array $artists = null;

    public function __construct()
    {
        $this->names = new PuzzleNamesFormData();
    }

    /**
     * The puzzle as it is now, in the names editor.
     */
    public static function fromPuzzle(PuzzleRecord $puzzle): self
    {
        $data = new self();
        $data->names = PuzzleNamesFormData::fromNames($puzzle->name, $puzzle->nameLanguage, $puzzle->alternativeNames);
        $data->recordVersion = $puzzle->recordVersion();
        $data->manufacturerId = $puzzle->manufacturerId;
        $data->piecesCount = $puzzle->piecesCount;
        $data->loadCodes($puzzle->ean, $puzzle->identificationNumber, currentEan: $puzzle->ean);
        $data->eanAbsent = $puzzle->eanAbsent;
        $data->artists = $puzzle->artists->ids();

        return $data;
    }

    /**
     * What the player proposed where they proposed something, the puzzle as it is now everywhere else - the other
     * names, the EANs and the brand codes are the puzzle's now with the proposal applied as a diff (reviewAlternativeNames(),
     * reviewEans() and reviewBrandCodes() of PuzzleChangeRequestOverview).
     */
    public static function fromChangeRequest(PuzzleChangeRequestOverview $request): self
    {
        $data = new self();
        $data->names = PuzzleNamesFormData::fromNames(
            $request->hasNameChange() && $request->proposedName !== null ? $request->proposedName : $request->puzzleName,
            $request->reviewNameLanguage(),
            $request->reviewAlternativeNames(),
        );
        // The proposal may add names: the cap counts the names the puzzle has
        $data->names->loadedAlternativeNamesCount = count($request->puzzleAlternativeNames);
        $data->recordVersion = $request->puzzleRecordVersion;
        $data->manufacturerId = $request->hasManufacturerChange() ? $request->proposedManufacturerId : $request->puzzleManufacturerId;
        $data->piecesCount = $request->hasPiecesCountChange() ? $request->proposedPiecesCount : $request->puzzlePiecesCount;
        $data->loadCodes(
            $request->hasEanChange() ? $request->reviewEans()->toStored() : $request->puzzleEan,
            $request->hasIdentificationNumberChange() ? $request->reviewBrandCodes()->toStored() : $request->puzzleIdentificationNumber,
            currentEan: $request->puzzleEan,
        );
        $data->image = $request->hasImageChange() ? $request->suggestedPictureAnswer() ?? PictureAnswer::Keep : PictureAnswer::Keep;
        $data->eanAbsent = $request->hasEanAbsentChange() || $request->puzzleEanAbsent;
        // The proposed artists (one deleted since by its name, approving creates it again), else the puzzle's now
        $data->artists = $request->reviewArtists();

        return $data;
    }

    /**
     * The validated form as the values to save - an uploaded photo always wins over the keep / proposed choice.
     */
    public function toValues(): PuzzleRecordValues
    {
        assert($this->piecesCount !== null);

        return new PuzzleRecordValues(
            name: $this->names->mainTitle(),
            nameLanguage: $this->names->nameLanguage,
            alternativeNames: $this->names->toPuzzleNames(),
            manufacturerId: $this->manufacturerId,
            piecesCount: $this->piecesCount,
            eans: $this->eanList(),
            brandCodes: $this->brandCodeList(),
            image: $this->puzzlePhoto !== null ? PuzzleImageChoice::Upload : $this->image->image(),
            uploadedImage: $this->puzzlePhoto,
            recordVersion: $this->recordVersion,
            eanAbsent: $this->eanAbsent,
            artists: $this->artists !== null ? ArtistChoices::fromSubmitted($this->artists) : null,
            boxPicture: $this->boxPictureChange(),
        );
    }

    private function boxPictureChange(): null|BoxPictureChange
    {
        $shown = $this->boxPictureShown ?? '';

        return match (true) {
            $this->boxPhoto !== null => BoxPictureChange::upload($this->boxPhoto, $shown),
            $this->boxPicture === BoxPictureChoice::Remove => BoxPictureChange::remove($shown),
            // The answer to a change request's picture - a photo of the moderator's own takes the place of all of them
            default => $this->puzzlePhoto === null ? $this->image->boxPicture($shown) : null,
        };
    }

    public function validate(ExecutionContextInterface $context): void
    {
        $this->validateCodes($context);
    }
}
