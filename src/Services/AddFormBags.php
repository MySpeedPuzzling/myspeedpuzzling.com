<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\AddPuzzle;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\IsIdFreeForNewBag;
use SpeedPuzzling\Web\Results\BagAnswer;
use SpeedPuzzling\Web\Results\BagQuestion;
use SpeedPuzzling\Web\Results\NewBag;
use SpeedPuzzling\Web\Results\PuzzleBag;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\PuzzleBoxes\BagQuestions;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleAddMode;
use SpeedPuzzling\Web\Value\PuzzleBagName;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The answer to "What did you solve?" of a sent form (docs/features/bag-question.md). Before the form is read, the puzzle in
 * it becomes the bag: every check, message and handler after that sees a result on an ordinary puzzle, known or new.
 * Without an answer nothing is touched and the whole is saved, as always.
 */
readonly final class AddFormBags
{
    public const string WHOLE = 'bag_of';
    public const string ANSWER = 'bag_answer';
    public const string BAG = 'bag';
    public const string LABEL = 'bag_label';
    public const string PIECES = 'bag_pieces';
    /** The edit form's: the add form has an id for a new puzzle anyway */
    public const string NEW_ID = 'bag_puzzle_id';

    /** As a new puzzle of the add form (PuzzleAddFormData) */
    private const int MIN_PIECES = 10;

    public function __construct(
        private BagQuestions $bagQuestions,
        private GetPuzzleOverview $getPuzzleOverview,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private MessageBusInterface $messageBus,
        private IsIdFreeForNewBag $isIdFreeForNewBag,
    ) {
    }

    /**
     * For the add form: a new bag is a new puzzle of it
     */
    public function applyToAddForm(Request $request, string $formName, string $playerId): null|BagAnswer
    {
        $answer = $this->applyTo($request, $formName, $playerId);

        if ($answer?->newBag === null) {
            return $answer;
        }

        $form = $request->request->all($formName);
        $form['puzzle'] = $answer->newBag->name;
        $form['brand'] = $answer->newBag->manufacturerId;
        $form['puzzlePiecesCount'] = (string) $answer->newBag->piecesCount;
        $form['puzzleEans'] = $answer->newBag->eans;
        $form['nameLanguage'] = $answer->newBag->nameLanguage ?? '';
        // What another new puzzle left in the fields nobody sees now
        unset($form['alternativeNames'], $form['puzzleBrandCodes']);
        $request->request->set($formName, $form);
        $request->request->remove('puzzle_artists');
        $request->request->remove(AddFormWhoSees::INPUT);

        $files = $request->files->all($formName);
        unset($files['puzzlePhoto']);
        $request->files->set($formName, $files);
        $keptPhotos = $request->request->all()[FormPhotoStash::REQUEST_KEY] ?? null;

        if (is_array($keptPhotos)) {
            unset($keptPhotos['puzzlePhoto']);
            $request->request->set(FormPhotoStash::REQUEST_KEY, $keptPhotos);
        }

        return $answer;
    }

    /**
     * For the edit form, which takes existing puzzles only: a new bag waits for addNewBag()
     */
    public function applyToEditForm(Request $request, string $formName, string $playerId): null|BagAnswer
    {
        return $this->applyTo($request, $formName, $playerId, knowsWhole: false);
    }

    /**
     * Sent again, the bag is there already and nothing is created (AddPuzzleHandler). The id is user input: under one of another
     * puzzle nothing would be created either, and the result would move to that puzzle
     *
     * @return UuidInterface The id the bag has
     */
    public function addNewBag(NewBag $newBag, UuidInterface $puzzleId, string $playerId, string $userId, UploadedFile $photo, null|UploadedImageMetadata $photoMetadata): UuidInterface
    {
        if ($this->isIdFreeForNewBag->check($puzzleId->toString(), $newBag->name, $playerId) === false) {
            $puzzleId = Uuid::uuid7();
        }

        $this->messageBus->dispatch(new AddPuzzle(
            puzzleId: $puzzleId,
            userId: $userId,
            puzzleName: $newBag->name,
            brand: $newBag->manufacturerId,
            piecesCount: $newBag->piecesCount,
            puzzlePhoto: $photo,
            eans: EanList::fromInputs($newBag->eans),
            brandCodes: BrandCodeList::fromInputs([]),
            puzzlePhotoBrowserMetadata: $photoMetadata,
            nameLanguage: $newBag->nameLanguage,
        ));

        return $puzzleId;
    }

    private function applyTo(Request $request, string $formName, string $playerId, bool $knowsWhole = true): null|BagAnswer
    {
        $form = $request->isMethod('POST') ? $request->request->all()[$formName] ?? null : null;
        $wholeId = strtolower(self::text($request, self::WHOLE));
        $puzzleId = is_array($form) ? $form['puzzle'] ?? null : null;

        // Another puzzle was picked since the question was asked
        if (is_array($form) === false || Uuid::isValid($wholeId) === false || is_string($puzzleId) === false || strtolower(trim($puzzleId)) !== $wholeId) {
            return null;
        }

        if (($form['mode'] ?? null) === PuzzleAddMode::Collection->value) {
            return null;
        }

        try {
            if ($this->secretPuzzleAccess->isHiddenFromViewer($wholeId)) {
                return null;
            }

            $whole = $this->getPuzzleOverview->byId($wholeId);
        } catch (PuzzleNotFound) {
            return null;
        }

        // The switch is not asked: an answer given before it went off is never saved as the whole
        $question = $this->bagQuestions->about($whole, $playerId, $knowsWhole);

        // A puzzle nobody is asked about has no bags, whatever was sent
        if ($question === null) {
            return null;
        }

        $answer = $this->read($request, $whole, $question);

        if ($answer->bag !== null) {
            $form['puzzle'] = $answer->bag->puzzleId;
            $form['brand'] = $answer->bag->manufacturerId;
            $request->request->set($formName, $form);
        }

        if ($answer->newBag !== null) {
            $request->request->set(AddFormSameBox::INPUT, '1');
            $request->request->set(AddFormSameBox::WITH, $whole->puzzleId);
        }

        return $answer;
    }

    private function read(Request $request, PuzzleOverview $whole, BagQuestion $question): BagAnswer
    {
        $said = self::text($request, self::ANSWER);

        if ($said !== BagQuestion::BAG) {
            return new BagAnswer($whole, $question->answered($said === BagQuestion::WHOLE ? $said : null));
        }

        $chosen = self::text($request, self::BAG);
        $bag = $question->bag(strtolower($chosen));

        if ($bag !== null) {
            return new BagAnswer($whole, $question->answered($said, $bag->puzzleId), $bag);
        }

        if ($chosen !== BagQuestion::NEW_BAG && $question->bags !== []) {
            return new BagAnswer($whole, $question->answered($said, problems: [self::BAG => 'puzzle_box.bags.tap']));
        }

        $typedLabel = self::text($request, self::LABEL);
        $typedPieces = self::text($request, self::PIECES);
        $mark = PuzzleBagName::typed($typedLabel);
        // Somebody added it already: never a second one
        $bag = $mark === null ? null : array_find($question->bags, static fn (PuzzleBag $known): bool => PuzzleBagName::same($known->mark, $mark));

        if ($bag !== null) {
            return new BagAnswer($whole, $question->answered($said, $bag->puzzleId), $bag);
        }

        $pieces = preg_match('/^\d{1,5}$/', (string) preg_replace('/[\s.,\x{00A0}\x{202F}]/u', '', $typedPieces), $match) === 1 ? (int) $match[0] : null;
        $problems = array_filter([
            self::LABEL => $mark === null ? 'forms.required_field' : null,
            self::PIECES => match (true) {
                trim($typedPieces) === '' => 'forms.required_field',
                $pieces === null || $pieces < self::MIN_PIECES || $pieces >= $whole->piecesCount => 'puzzle_box.bags.pieces_wrong',
                default => null,
            },
        ]);
        $question = $question->answered($said, BagQuestion::NEW_BAG, $typedLabel, $typedPieces, $problems);

        if ($mark === null || $pieces === null || $problems !== []) {
            return new BagAnswer($whole, $question);
        }

        $eans = EanList::fromStored($whole->puzzleEan)->codes();

        return new BagAnswer($whole, $question, newBag: new NewBag(
            name: PuzzleBagName::inCatalogue($whole->puzzleName, $mark),
            piecesCount: $pieces,
            manufacturerId: $whole->manufacturerId,
            // Several codes: nobody knows which one is on this box
            eans: count($eans) === 1 ? $eans : [],
            nameLanguage: $whole->nameLanguage,
        ));
    }

    private static function text(Request $request, string $name): string
    {
        $value = $request->request->all()[$name] ?? null;

        return is_string($value) ? trim($value) : '';
    }
}
