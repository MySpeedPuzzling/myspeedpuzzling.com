<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\CopyPhotoUnreadable;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\FormData\PuzzleAddFormData;
use SpeedPuzzling\Web\Message\AddUnlistedPuzzle;
use SpeedPuzzling\Web\Message\AddUnlistedSolve;
use SpeedPuzzling\Web\Query\GetManufacturers;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\AddFormWhoSeesState;
use SpeedPuzzling\Web\Services\DataImport\ImportRowAdder;
use SpeedPuzzling\Web\Services\Unlisted\ViewerUnlistedPuzzles;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleAddMode;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedCollectionPlace;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedPuzzleAdded;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedPuzzleSolved;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolve;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolveOutcome;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\ClearableErrorsInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Who can see this puzzle?" of a new puzzle (docs/features/data-import/unlisted-puzzles.md "On the add form"): in "Puzzle to
 * Collection" it is kept in the collection, in Speed Puzzling and Relax with its solve. Beside the form like the box of several
 * puzzles (AddFormSameBox): one plain value no form child knows, a kill switch (ONLY_ME_IN_ADD_FORM).
 *
 * Only the exact answer "me" is the rare one. No answer, an unknown one and a page rendered before are Everybody, the way every
 * new puzzle goes. The other direction fails closed: a puzzle somebody wants for themselves is refused, never made public.
 */
readonly final class AddFormWhoSees
{
    public const string INPUT = 'puzzle_for';
    public const string EVERYBODY = 'everybody';
    public const string ONLY_ME = 'me';
    private const string NO_RESULT = 'add_form_who.no_result';
    /**
     * What a solve only the player sees has no room for. The form sends it along (pale, `inert`): it is not read, and a mistake
     * in it stops nothing.
     */
    private const array WITHOUT_ROOM = ['competition', 'unfinished', 'piecesPlaced', 'timeLimitMinutes', 'unboxed', 'finishedPuzzlesPhoto'];
    /** The form sent again with another name: the first puzzle still lies there, the collection's box shows the way to it, once */
    public const string STILL_THERE_FLASH = 'add_form_who.still_there';

    public function __construct(
        private PuzzleRepository $puzzleRepository,
        private GetManufacturers $getManufacturers,
        private GetPlayerCollections $getPlayerCollections,
        private ViewerUnlistedPuzzles $viewerUnlistedPuzzles,
        private CoPuzzlerPicker $coPuzzlerPicker,
        private MistypedYearNormalizer $mistypedYearNormalizer,
        private MessageBusInterface $messageBus,
        private TranslatorInterface $translator,
        #[Autowire(param: 'onlyMeInAddForm')]
        private bool $enabled,
    ) {
    }

    /**
     * The question as the form opens with it, null = switched off
     *
     * @param null|string $refusal What refusal() said of this save
     */
    public function forForm(Request $request, null|string $refusal, bool $fromStopwatch): null|AddFormWhoSeesState
    {
        return $this->enabled ? new AddFormWhoSeesState($this->isOnlyMe($request), $refusal === self::NO_RESULT, $fromStopwatch) : null;
    }

    /**
     * The answer alone: the question is sent along also where it was not on the screen (an existing puzzle, another mode)
     */
    public function isOnlyMe(Request $request): bool
    {
        return $request->isMethod('POST') && ($request->request->all()[self::INPUT] ?? null) === self::ONLY_ME;
    }

    /**
     * The answer to a new puzzle. An existing one is in the catalogue: there is nothing to answer.
     */
    public function isForThePlayerAlone(Request $request, PuzzleAddFormData $data): bool
    {
        return $this->isOnlyMe($request)
            && $data->puzzle !== null
            && trim($data->puzzle) !== ''
            && Uuid::isValid($data->puzzle) === false;
    }

    /**
     * Why such a puzzle cannot be saved, null = it can
     *
     * @return null|string A translation key
     */
    public function refusal(PuzzleAddMode $mode, UuidInterface $newPuzzleId, bool $fromStopwatch): null|string
    {
        if ($this->enabled === false) {
            return 'add_form_who.error.switched_off';
        }

        // A stopwatch is finished with a puzzle of the database (Stopwatch::finish())
        if ($mode !== PuzzleAddMode::Collection && $fromStopwatch) {
            return self::NO_RESULT;
        }

        // The same form was saved for everybody before (Back, or its collection was refused): too late to hide it
        return $this->puzzleRepository->findById($newPuzzleId) === null ? null : 'add_form_who.error.public_already';
    }

    /**
     * Right after the form was read: what has no room is taken out of it, before anything judges it
     *
     * @param FormInterface<PuzzleAddFormData> $form
     */
    public function leaveOutWhatHasNoRoom(FormInterface $form, PuzzleAddFormData $data): void
    {
        foreach (self::WITHOUT_ROOM as $field) {
            $child = $form->has($field) ? $form->get($field) : null;

            if ($child instanceof ClearableErrorsInterface) {
                $child->clearErrors(true);
            }
        }

        // "I didn't finish" asks for no time
        if ($data->isUnfinished() && $data->hasTime() === false) {
            $form->get('timeMinutes')->addError(new FormError($this->translator->trans('forms.time_required')));
        }

        $data->unfinished = false;
    }

    /**
     * The solve as it is kept, with what was typed wrong said on the form
     *
     * @param FormInterface<PuzzleAddFormData> $form
     * @param array<string> $groupPlayers "#CODE" or a guest's name
     *
     * @return null|UnlistedSolve null = the form has the mistakes now
     */
    public function solveOf(FormInterface $form, PuzzleAddFormData $data, array $groupPlayers, bool $withoutDate): null|UnlistedSolve
    {
        $isSpeed = $data->mode === PuzzleAddMode::SpeedPuzzling;
        // Guests, all of them: by the name the picker showed, nobody is told
        $people = ImportRowAdder::people(array_column($this->coPuzzlerPicker->formState($groupPlayers)['chips'], 'label'));
        $comment = trim((string) $data->comment);

        if (mb_strlen($comment) > UnlistedSolve::COMMENT_MAX_LENGTH) {
            $form->get('comment')->addError(new FormError($this->translator->trans('add_form_who.error.comment_too_long', ['%max%' => UnlistedSolve::COMMENT_MAX_LENGTH])));
        }

        if (count($people) > UnlistedSolve::MAX_PEOPLE) {
            $form->addError(new FormError($this->translator->trans('unlisted_puzzles.solve.too_many_people', ['%max%' => UnlistedSolve::MAX_PEOPLE])));
        }

        if (array_any($people, static fn (string $name): bool => mb_strlen($name) > UnlistedSolve::NAME_MAX_LENGTH)) {
            $form->addError(new FormError($this->translator->trans('unlisted_puzzles.solve.name_too_long', ['%max%' => UnlistedSolve::NAME_MAX_LENGTH])));
        }

        if ($form->isValid() === false) {
            return null;
        }

        return new UnlistedSolve(
            seconds: $isSpeed ? SolvingTime::fromHoursMinutesSeconds($data->timeHours, $data->timeMinutes, $data->timeSeconds)->seconds : null,
            day: $isSpeed === false && $withoutDate ? null : $this->mistypedYearNormalizer->normalizeFinishedAt($data->finishedAt)?->format('Y-m-d'),
            people: $people,
            firstTry: $isSpeed && $data->firstAttempt,
            comment: $comment === '' ? null : $comment,
        );
    }

    /**
     * The puzzle and its solve. Two steps, each its own transaction: when the second one fails the puzzle is there without it,
     * and the same form sent again finds the puzzle and adds the solve.
     *
     * @throws CopyPhotoUnreadable
     * @throws UnlistedPuzzleNotFound the id is somebody else's
     * @throws MessengerException
     */
    public function saveSolved(PuzzleAddFormData $data, UnlistedSolve $solve, UuidInterface $newPuzzleId, UuidInterface $solveId, string $playerId): UnlistedPuzzleSolved
    {
        $added = $this->keep($data, $newPuzzleId, $playerId, null);

        if ($added->matchedPuzzleId !== null) {
            return new UnlistedPuzzleSolved(
                $added->unlistedPuzzleId,
                UnlistedSolveOutcome::Matched,
                matchedPuzzleName: $this->puzzleRepository->findById(Uuid::fromString($added->matchedPuzzleId))?->name,
            );
        }

        $outcome = $this->messageBus->dispatch(new AddUnlistedSolve($solveId, $added->unlistedPuzzleId, $playerId, $solve))->last(HandledStamp::class)?->getResult();
        assert($outcome instanceof UnlistedSolveOutcome);

        return new UnlistedPuzzleSolved($added->unlistedPuzzleId, $outcome, stillThereName: $added->stillThere?->name);
    }

    /**
     * @param null|string $collectionId null = the main collection
     *
     * @throws CollectionNotFound
     * @throws CopyPhotoUnreadable
     * @throws UnlistedPuzzleNotFound the id is somebody else's
     * @throws MessengerException
     */
    public function save(PuzzleAddFormData $data, UuidInterface $newPuzzleId, string $playerId, null|string $collectionId): UnlistedPuzzleAdded
    {
        return $this->keep($data, $newPuzzleId, $playerId, new UnlistedCollectionPlace($collectionId, $data->collectionComment));
    }

    /**
     * @throws MessengerException
     */
    private function keep(PuzzleAddFormData $data, UuidInterface $newPuzzleId, string $playerId, null|UnlistedCollectionPlace $place): UnlistedPuzzleAdded
    {
        $added = $this->messageBus->dispatch(new AddUnlistedPuzzle(
            unlistedPuzzleId: $newPuzzleId,
            playerId: $playerId,
            name: trim((string) $data->puzzle),
            piecesCount: $data->puzzlePiecesCount,
            brandText: $this->brandAsText($data->brand),
            picture: $data->puzzlePhoto,
            browserMetadata: $data->puzzlePhotoBrowserMetadata,
            eans: EanList::fromInputs($data->puzzleEans)->codes(),
            brandCodes: BrandCodeList::fromInputs($data->puzzleBrandCodes)->codes(),
            place: $place,
        ))->last(HandledStamp::class)?->getResult();

        assert($added instanceof UnlistedPuzzleAdded);
        $this->viewerUnlistedPuzzles->remember(true);

        return $added;
    }

    /**
     * What the player is told after it. One that lay in another collection is said to have moved, or it would seem to have
     * vanished there.
     */
    public function savedWords(UnlistedPuzzleAdded $added, string $puzzleName, string $playerId, string $collectionName): string
    {
        if ($added->movedFrom === null) {
            return $this->translator->trans('add_form_who.saved', ['%puzzle%' => $puzzleName, '%collection%' => $collectionName]);
        }

        return $this->translator->trans('add_form_who.moved', [
            '%puzzle%' => $puzzleName,
            '%from%' => $this->nameOf($added->movedFrom->collectionId, $playerId),
            '%collection%' => $collectionName,
        ]);
    }

    private function nameOf(null|string $collectionId, string $playerId): string
    {
        // Asked again, not taken from the form: without a membership that one knows the main collection only
        foreach ($collectionId === null ? [] : $this->getPlayerCollections->byPlayerId($playerId) as $collection) {
            if ($collection->collectionId === $collectionId) {
                return $collection->name;
            }
        }

        return $this->translator->trans('collections.system_name');
    }

    /**
     * A brand picked from the list is sent as its id, a typed one as it was typed. No brand is ever made here.
     */
    private function brandAsText(null|string $brand): null|string
    {
        $brand = trim((string) $brand);

        return Uuid::isValid($brand) ? $this->getManufacturers->namesByIds([$brand])[strtolower($brand)] ?? null : $brand;
    }
}
