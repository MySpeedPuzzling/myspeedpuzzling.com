<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleAddMode;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Positive;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class PuzzleAddFormData
{
    // Mode selection
    public PuzzleAddMode $mode = PuzzleAddMode::SpeedPuzzling;

    // Puzzle selection (all modes)
    // An id, or the typed name of a new one - as long as its column
    #[Length(max: PuzzleNames::MAX_NAME_LENGTH, maxMessage: 'puzzle_names.name_too_long')]
    public null|string $brand = null;

    #[Length(max: PuzzleNames::MAX_NAME_LENGTH, maxMessage: 'puzzle_names.name_too_long')]
    public null|string $puzzle = null;

    // New puzzle fields (all modes when creating new)
    #[Positive]
    #[Range(min: 10, max: 99999)]
    public null|int $puzzlePiecesCount = null;

    public null|UploadedFile $puzzlePhoto = null;

    // Not a form field: what the browser read from the photo before it shrank it (FormPhotoStash::browserMetadata(),
    // docs/features/upload-image-metadata.md) - set by the controller after handleRequest()
    public null|UploadedImageMetadata $puzzlePhotoBrowserMetadata = null;

    /**
     * The new puzzle's barcode - the form shows one input (CodeListType, more only from a form rendered before), blank
     * inputs are dropped
     *
     * @var array<int, null|string>
     */
    #[Count(max: EanList::FORM_MAX_CODES)]
    #[All([new Length(max: 30)])]
    public array $puzzleEans = [];

    /**
     * The new puzzle's brand code - one input, like the barcode
     *
     * @var array<int, null|string>
     */
    #[Count(max: BrandCodeList::FORM_MAX_CODES)]
    #[All([new Length(max: 50)])]
    public array $puzzleBrandCodes = [];

    // The language of a new puzzle's name when its box has no English title - null = English, or not known
    public null|string $nameLanguage = null;

    /**
     * Names of other boxes of a new puzzle ("+ name in another language") - rows without a name are dropped
     *
     * @var array<PuzzleNameFormData>
     */
    #[Valid]
    public array $alternativeNames = [];

    // Speed Puzzling specific - time as separate fields
    #[PositiveOrZero]
    #[Range(max: 999)]
    public int $timeHours = 0;

    #[PositiveOrZero]
    #[Range(max: 59)]
    public int $timeMinutes = 0;

    #[PositiveOrZero]
    #[Range(max: 59)]
    public int $timeSeconds = 0;

    public null|string $competition = null;

    // "I didn't finish within the time limit" + the pieces placed when the time ran out
    // (docs/features/competitions-management/unfinished-results-plan.md) - read only through isUnfinished() /
    // piecesPlacedCount(): posted by a hidden or relax/collection form they mean nothing, and never invalidate the form
    public bool $unfinished = false;

    public null|string $piecesPlaced = null;

    // The round's time limit, asked only while the round has none (unfinished-results-plan.md "Typed time limit") - read
    // only through timeLimitMinutesCount(), never invalidating the form
    public null|string $timeLimitMinutes = null;

    /**
     * Saved as an unfinished result: Speed Puzzling with the switch on - the time fields hold the total time then
     */
    public function isUnfinished(): bool
    {
        return $this->mode === PuzzleAddMode::SpeedPuzzling && $this->unfinished;
    }

    /**
     * The pieces placed as typed - null when empty or no whole number
     */
    public function piecesPlacedCount(): null|int
    {
        $value = trim($this->piecesPlaced ?? '');

        return $value !== '' && strlen($value) <= 6 && ctype_digit($value) ? (int) $value : null;
    }

    /**
     * The time limit as typed, in minutes - null when empty or no whole number (the range is the save's:
     * UnfinishedResultNeedsTypedTimeLimit::acceptable())
     */
    public function timeLimitMinutesCount(): null|int
    {
        $value = trim($this->timeLimitMinutes ?? '');

        return $value !== '' && strlen($value) <= 4 && ctype_digit($value) ? (int) $value : null;
    }

    public function getTimeAsString(): null|string
    {
        if ($this->hasTime() === false) {
            return null;
        }

        $solvingTime = SolvingTime::fromHoursMinutesSeconds(
            $this->timeHours,
            $this->timeMinutes,
            $this->timeSeconds,
        );

        return $solvingTime->toTimeString();
    }

    public function hasTime(): bool
    {
        return $this->timeHours > 0
            || $this->timeMinutes > 0
            || $this->timeSeconds > 0;
    }

    public bool $firstAttempt = false;

    public bool $unboxed = false;

    // Speed Puzzling & Relax common fields
    public null|DateTimeImmutable $finishedAt;

    public null|string $comment = null;

    public null|UploadedFile $finishedPuzzlesPhoto = null;

    // Not a form field: what the browser read from the photo before it shrank it (FormPhotoStash::browserMetadata(),
    // docs/features/upload-image-metadata.md) - set by the controller after handleRequest()
    public null|UploadedImageMetadata $finishedPuzzlesPhotoBrowserMetadata = null;

    // Collection specific
    #[Length(max: 100)]
    public null|string $collection = null;

    #[Length(max: 500)]
    public null|string $collectionDescription = null;

    public CollectionVisibility $collectionVisibility = CollectionVisibility::Private;

    #[Length(max: 500)]
    public null|string $collectionComment = null;

    /**
     * @param DateTimeImmutable $finishedAt the default day - the player's today, passed in (a form data object reads no clock)
     */
    public function __construct(DateTimeImmutable $finishedAt)
    {
        $this->finishedAt = $finishedAt;
    }

    #[Callback]
    public function validateFinishedAtForSpeed(ExecutionContextInterface $context): void
    {
        if ($this->mode === PuzzleAddMode::SpeedPuzzling && $this->finishedAt === null) {
            $context->buildViolation('finished_at_required_for_speed')
                ->atPath('finishedAt')
                ->addViolation();
        }
    }

    #[Callback]
    public function validatePuzzleEan(ExecutionContextInterface $context): void
    {
        // Only a new puzzle takes the codes - shown exactly then (`hide_new_puzzle`), so a code left
        // hidden in a field (e.g. from a scan) never blocks saving a result of an existing puzzle
        if ($this->addsNewPuzzle()) {
            EanList::addInputViolations($context, 'puzzleEans', $this->puzzleEans, null);
            BrandCodeList::addViolations($context, 'puzzleBrandCodes', $this->puzzleBrandCodes);
        }
    }

    #[Callback]
    public function validateAlternativeNames(ExecutionContextInterface $context): void
    {
        // Like the code: rows left hidden under an existing puzzle never block a save
        if ($this->addsNewPuzzle() && $this->toPuzzleNames()->count() > PuzzleNames::FORM_MAX_NAMES) {
            $context->buildViolation('puzzle_names.too_many_names')
                ->setParameter('%limit%', (string) PuzzleNames::FORM_MAX_NAMES)
                ->atPath('alternativeNames')
                ->addViolation();
        }
    }

    /**
     * The other names of the new puzzle in the order typed - the entity cleans and merges them
     */
    public function toPuzzleNames(): PuzzleNames
    {
        $names = [];

        foreach ($this->alternativeNames as $row) {
            $name = trim($row->name ?? '');

            if ($name !== '') {
                $names[] = new PuzzleName($name, $row->language !== null && $row->language !== '' ? $row->language : null);
            }
        }

        return new PuzzleNames($names);
    }

    private function addsNewPuzzle(): bool
    {
        return $this->puzzle !== null
            && trim($this->puzzle) !== ''
            && Uuid::isValid($this->puzzle) === false
            && $this->brand !== null;
    }
}
