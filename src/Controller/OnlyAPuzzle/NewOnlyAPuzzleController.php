<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlyAPuzzle;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Controller\DataImport\ImportsHomeController;
use SpeedPuzzling\Web\Exceptions\CopyPhotoUnreadable;
use SpeedPuzzling\Web\Exceptions\PuzzleIdTaken;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\FormData\OwnPuzzleFormData;
use SpeedPuzzling\Web\FormData\UnlistedCatalogueProposalFormData;
use SpeedPuzzling\Web\FormType\OwnPuzzleFormType;
use SpeedPuzzling\Web\FormType\UnlistedCatalogueProposalFormType;
use SpeedPuzzling\Web\Message\AddPuzzle;
use SpeedPuzzling\Web\Message\AddUnlistedPuzzle;
use SpeedPuzzling\Web\Results\ImportCataloguePuzzle;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Unlisted\OnlyAPuzzlePage;
use SpeedPuzzling\Web\Services\Unlisted\ViewerUnlistedPuzzles;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedPuzzleAdded;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Only a puzzle", a new one (docs/features/data-import/unlisted-puzzles.md "Added by hand"): who can see it?
 *
 * - **Everybody** (chosen first, what nearly everybody wants): the add-result form's own message, `AddPuzzle`, unchanged - a
 *   puzzle of the database, public at once and checked by a moderator. Then the puzzle's page.
 * - **Only me** (`?who=me`): the player's own unlisted puzzle with its private picture - AddUnlistedPuzzle. Then their list
 *   "Unlisted puzzles", the new one first.
 *
 * On the way to an offer (`?for=offer`) nothing is asked: it is for everybody, and the offer's form comes after it.
 *
 * Two forms on one page, each with its own fields and rules; only the chosen one is shown and sent. Which one it is stands in
 * the address (only `me` is Only me), so a request too large to arrive with its fields still knows. The id of the new puzzle
 * travels with the form: sent again, it makes nothing twice.
 */
final class NewOnlyAPuzzleController extends AbstractController
{
    public function __construct(
        readonly private OnlyAPuzzlePage $page,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ViewerUnlistedPuzzles $viewerUnlistedPuzzles,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private FormPhotoStash $formPhotoStash,
        readonly private LoggerInterface $logger,
        readonly private RateLimiterFactoryInterface $onlyAPuzzleLimiter,
    ) {
    }

    #[Route(
        path: '/{_locale}/only-a-puzzle/new',
        name: 'only_a_puzzle_new',
        requirements: ['_locale' => ImportsHomeController::LOCALES],
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $forAnOffer = $this->page->isForAnOffer();

        if ($forAnOffer && $this->page->mayOffer() === false) {
            // There it says that offers are for members
            return $this->redirectToRoute('only_a_puzzle', ['for' => OnlyAPuzzlePage::OFFER]);
        }

        $forEverybody = $this->page->isOnlyForMe() === false;
        $submittedId = $request->request->getString('new_puzzle_id');
        $newPuzzleId = Uuid::isValid($submittedId) ? Uuid::fromString($submittedId) : Uuid::uuid7();
        $typed = $this->page->typed();

        $own = new OwnPuzzleFormData();
        $own->name = $typed === '' ? null : $typed;
        $everybodys = new UnlistedCatalogueProposalFormData();
        $everybodys->name = $own->name;
        $ownForm = $this->createForm(OwnPuzzleFormType::class, $own);
        $everybodysForm = $this->createForm(UnlistedCatalogueProposalFormType::class, $everybodys, ['short' => true]);
        $form = $forEverybody ? $everybodysForm : $ownForm;
        $signedInId = $this->page->signedInId();
        $restored = [];
        $notice = null;
        $saved = null;
        $alreadyThere = [];

        // A request above PHP's post_max_size arrives without any field: a photo too large, not a forged form
        $tooLarge = $request->isMethod('POST')
            && $request->request->count() === 0
            && $request->files->count() === 0
            && (int) $request->headers->get('Content-Length') > 0;

        if ($tooLarge) {
            $notice = $this->translator->trans('unlisted_puzzles.catalogue.form.photo_too_large', ['%megabytes%' => intdiv(UnlistedCatalogueProposalFormType::MAX_PHOTO_BYTES, 1_000_000)]);
        } elseif ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid(OnlyAPuzzlePage::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            // A photo of a refused form comes back
            $restored = $this->formPhotoStash->restore($request, $form, $signedInId);
            $form->handleRequest($request);
            $this->formPhotoStash->reportLost($form, $restored);

            if ($form->isSubmitted() && $form->isValid()) {
                if ($this->onlyAPuzzleLimiter->create($signedInId)->consume()->isAccepted() === false) {
                    $notice = $this->translator->trans('only_a_puzzle.too_many');
                } elseif ($forEverybody) {
                    $alreadyThere = $this->notLookedAtYet($request, $this->page->alreadyThere($everybodys));
                    $saved = $alreadyThere === [] ? $this->addForEverybody($everybodysForm, $everybodys, $newPuzzleId) : null;
                } else {
                    $saved = $this->keepForThePlayer($ownForm, $own, $newPuzzleId);
                }

                if ($saved !== null) {
                    $this->page->forgetTyped();
                    $this->formPhotoStash->forget($restored, $signedInId);

                    return $saved;
                }
            }
        }

        $keptPhoto = $this->formPhotoStash->keep($form, $restored, $signedInId)['photo'] ?? null;
        $response = $this->render('only_a_puzzle/new.html.twig', [
            'for_everybody' => $forEverybody,
            'for' => $forAnOffer ? OnlyAPuzzlePage::OFFER : null,
            'own_form' => $ownForm->createView(),
            'everybodys_form' => UnlistedCatalogueProposalFormType::viewOf($everybodysForm, $forEverybody ? $keptPhoto : null),
            'kept_photo' => $keptPhoto,
            'new_puzzle_id' => $newPuzzleId->toString(),
            'already_there' => $alreadyThere,
            // Seen once is enough, also when the form comes back for another reason
            'looked_at' => $alreadyThere === [] ? $request->request->getString('looked_at') : implode(',', array_map(static fn (ImportCataloguePuzzle $puzzle): string => $puzzle->puzzleId, $alreadyThere)),
            'notice' => $notice,
        ], new Response(status: $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    /**
     * @param FormInterface<OwnPuzzleFormData|UnlistedCatalogueProposalFormData> $form
     */
    private function keepForThePlayer(FormInterface $form, OwnPuzzleFormData $data, UuidInterface &$newPuzzleId): null|Response
    {
        try {
            $added = $this->messageBus->dispatch(new AddUnlistedPuzzle(
                unlistedPuzzleId: $newPuzzleId,
                playerId: $this->page->signedInId(),
                name: trim((string) $data->name),
                piecesCount: $data->piecesCount,
                brandText: $data->brand,
                picture: $data->photo,
            ))->last(HandledStamp::class)?->getResult();
        } catch (CopyPhotoUnreadable) {
            $form->get('photo')->addError(new FormError($this->translator->trans('copy_photos.error.unreadable')));

            return null;
        } catch (UnlistedPuzzleNotFound) {
            // The id was user input and is somebody else's: with a fresh one the next submit goes through
            $newPuzzleId = Uuid::uuid7();
            $form->addError(new FormError($this->translator->trans('unlisted_puzzles.catalogue.failed')));

            return null;
        } catch (MessengerException $exception) {
            $this->logger->error('Only a puzzle: a private puzzle could not be saved.', ['exception' => $exception]);
            $form->addError(new FormError($this->translator->trans('unlisted_puzzles.catalogue.failed')));

            return null;
        }

        assert($added instanceof UnlistedPuzzleAdded);
        $this->viewerUnlistedPuzzles->remember(true);

        if ($added->alreadyThere) {
            $this->addFlash('info', $this->translator->trans('only_a_puzzle.already_yours'));

            return $this->redirectToRoute('unlisted_puzzle', ['unlistedPuzzleId' => $added->unlistedPuzzleId]);
        }

        $this->addFlash(OnlyAPuzzlePage::SAVED_FLASH, $added->unlistedPuzzleId);

        return $this->redirectToRoute('unlisted_puzzles');
    }

    /**
     * @param FormInterface<OwnPuzzleFormData|UnlistedCatalogueProposalFormData> $form
     */
    private function addForEverybody(FormInterface $form, UnlistedCatalogueProposalFormData $data, UuidInterface &$newPuzzleId): null|Response
    {
        $userId = $this->retrieveLoggedUserProfile->getProfile()?->userId;

        if ($userId === null || $data->photo === null || $data->piecesCount === null) {
            return null;
        }

        try {
            // Sent again, the puzzle is already there and the handler creates nothing
            $this->messageBus->dispatch(new AddPuzzle(
                puzzleId: $newPuzzleId,
                userId: $userId,
                puzzleName: trim((string) $data->name),
                brand: trim((string) $data->brand),
                piecesCount: $data->piecesCount,
                puzzlePhoto: $data->photo,
                eans: EanList::fromInputs([$data->ean]),
                brandCodes: BrandCodeList::fromInputs([]),
            ));
        } catch (MessengerException $exception) {
            // The bus wraps it: the handler's own refusal is inside
            $isIdTaken = $exception->getPrevious() instanceof PuzzleIdTaken;

            if ($isIdTaken) {
                // User input: with a fresh one the next submit goes through
                $newPuzzleId = Uuid::uuid7();
            }

            $this->logger->log($isIdTaken ? 'info' : 'error', 'Only a puzzle: a new puzzle could not be created.', ['exception' => $exception]);
            $form->addError(new FormError($this->translator->trans('unlisted_puzzles.catalogue.failed')));

            return null;
        }

        if ($this->page->isForAnOffer()) {
            // It stays on the page: whoever makes no offer after all has to know that the puzzle is in
            $this->addFlash('stays', $this->translator->trans('only_a_puzzle.offer.now_the_offer', ['%puzzle%' => trim((string) $data->name)]));

            return $this->redirectToRoute('sellswap_add', ['puzzleId' => $newPuzzleId->toString()]);
        }

        $this->addFlash('info', $this->translator->trans('flashes.new_puzzle_public'));

        return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $newPuzzleId->toString()]);
    }

    /**
     * The puzzles the player has not been shown yet. Once they saw them and send the form again, theirs is another one.
     *
     * @param list<ImportCataloguePuzzle> $puzzles
     *
     * @return list<ImportCataloguePuzzle>
     */
    private function notLookedAtYet(Request $request, array $puzzles): array
    {
        $lookedAt = explode(',', $request->request->getString('looked_at'));
        $new = array_filter($puzzles, static fn (ImportCataloguePuzzle $puzzle): bool => in_array($puzzle->puzzleId, $lookedAt, true) === false);

        return $new === [] ? [] : $puzzles;
    }
}
