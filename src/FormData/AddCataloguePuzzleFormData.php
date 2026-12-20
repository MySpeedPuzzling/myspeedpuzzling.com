<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Timezone;
use Symfony\Component\Validator\Constraints\Uuid;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The moderators' "Add puzzle" (AddCataloguePuzzleFormType): a puzzle for the catalogue and nothing else. Only the name,
 * the brand, the pieces and the photo of the box are required.
 */
#[Callback('validate')]
final class AddCataloguePuzzleFormData
{
    use PuzzleCodesFields;

    // The new puzzle's id, chosen when the form is opened: the same form sent twice adds one puzzle
    #[NotBlank]
    #[Uuid]
    public null|string $puzzleId = null;

    #[Valid]
    public PuzzleNamesFormData $names;

    // A brand id, or a typed name (ManufacturerResolver)
    #[NotBlank]
    #[Length(max: 255)]
    public null|string $brand = null;

    #[NotBlank]
    #[Range(min: 10, max: 99999)]
    public null|int $piecesCount = null;

    /**
     * @var list<string> ids, or ArtistChoices::NEW_PREFIX + a typed name (ArtistPickerType)
     */
    public array $artists = [];

    // A new puzzle is never added without one (PuzzleBoxPhoto)
    #[NotBlank(message: 'A photo of the box is needed - a new puzzle is never added without one.')]
    public null|UploadedFile $puzzlePhoto = null;

    // The day and time as typed, in $hideTimezone - empty = public at once
    public null|DateTimeImmutable $hideUntil = null;

    #[NotBlank]
    #[Timezone]
    public null|string $hideTimezone = 'UTC';

    public PuzzleHideMode $hideMode = PuzzleHideMode::Entirely;

    #[Length(max: 2000)]
    public null|string $note = null;

    // Back to an empty form with the same brand and pieces
    public bool $addAnother = false;

    public function __construct()
    {
        $this->names = new PuzzleNamesFormData();
    }

    /**
     * The moment itself, in UTC - how the puzzle's dates are stored and compared.
     */
    public function hideUntilInstant(): null|DateTimeImmutable
    {
        if ($this->hideUntil === null || $this->hideTimezone === null) {
            return null;
        }

        return new DateTimeImmutable($this->hideUntil->format('Y-m-d H:i:s'), new DateTimeZone($this->hideTimezone))
            ->setTimezone(new DateTimeZone('UTC'));
    }

    public function validate(ExecutionContextInterface $context): void
    {
        $this->validateCodes($context);
    }
}
