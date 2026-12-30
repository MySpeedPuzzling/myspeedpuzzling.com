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
use SpeedPuzzling\Web\Query\GetManufacturers;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\AddFormWhoSeesState;
use SpeedPuzzling\Web\Services\Unlisted\ViewerUnlistedPuzzles;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleAddMode;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedCollectionPlace;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedPuzzleAdded;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Who can see this puzzle?" of a new puzzle in "Puzzle to Collection" (docs/features/data-import/unlisted-puzzles.md "On the
 * add form"). Beside the form like the box of several puzzles (AddFormSameBox): one plain value no form child knows, a kill
 * switch (ONLY_ME_IN_ADD_FORM).
 *
 * Only the exact answer "me" is the rare one. No answer, an unknown one and a page rendered before are Everybody, the way every
 * new puzzle goes. The other direction fails closed: a puzzle somebody wants for themselves is refused, never made public.
 */
readonly final class AddFormWhoSees
{
    public const string INPUT = 'puzzle_for';
    public const string EVERYBODY = 'everybody';
    public const string ONLY_ME = 'me';
    /** The form sent again with another name: the first puzzle still lies there, the collection's box shows the way to it, once */
    private const string NO_RESULT = 'add_form_who.no_result';
    public const string STILL_THERE_FLASH = 'add_form_who.still_there';

    public function __construct(
        private PuzzleRepository $puzzleRepository,
        private GetManufacturers $getManufacturers,
        private GetPlayerCollections $getPlayerCollections,
        private ViewerUnlistedPuzzles $viewerUnlistedPuzzles,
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
    public function forForm(Request $request, null|string $refusal): null|AddFormWhoSeesState
    {
        return $this->enabled ? new AddFormWhoSeesState($this->isOnlyMe($request), $refusal === self::NO_RESULT) : null;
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
    public function refusal(PuzzleAddMode $mode, UuidInterface $newPuzzleId): null|string
    {
        if ($this->enabled === false) {
            return 'add_form_who.error.switched_off';
        }

        if ($mode !== PuzzleAddMode::Collection) {
            return self::NO_RESULT;
        }

        // The same form was saved for everybody before (Back, or its collection was refused): too late to hide it
        return $this->puzzleRepository->findById($newPuzzleId) === null ? null : 'add_form_who.error.public_already';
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
            place: new UnlistedCollectionPlace($collectionId, $data->collectionComment),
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
