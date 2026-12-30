<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SellSwap;

use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Exceptions\PuzzleIsOfferedInBox;
use SpeedPuzzling\Web\Services\RefusedOfferWords;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\ListingPhotoLimits;
use SpeedPuzzling\Web\FormData\AddToSellSwapListFormData;
use SpeedPuzzling\Web\FormType\AddToSellSwapListFormType;
use SpeedPuzzling\Web\Message\AddPuzzleToSellSwapList;
use SpeedPuzzling\Web\Query\GetBorrowRequests;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetMarketplaceEvents;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Services\ListingPhotos\ListingPhotoPicker;
use SpeedPuzzling\Web\Services\ListingPhotos\ListingPhotoPublisher;
use SpeedPuzzling\Web\Services\OwnedListGuard;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

final class AddPuzzleToSellSwapListController extends AbstractController
{
    public function __construct(
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetSellSwapListItems $getSellSwapListItems,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private GetUnsolvedPuzzles $getUnsolvedPuzzles,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetMarketplaceEvents $getMarketplaceEvents,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private ListingPhotoPicker $listingPhotoPicker,
        readonly private ListingPhotoPublisher $listingPhotoPublisher,
        readonly private OwnedListGuard $ownedListGuard,
        readonly private GetBorrowRequests $getBorrowRequests,
        readonly private PlayerRepository $playerRepository,
        readonly private RefusedOfferWords $refusedOfferWords,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/prodat-vymenit/{puzzleId}/pridat',
            'en' => '/en/sell-swap/{puzzleId}/add',
            'es' => '/es/vender-intercambiar/{puzzleId}/agregar',
            'ja' => '/ja/sell-swap/{puzzleId}/add',
            'fr' => '/fr/vendre-echanger/{puzzleId}/ajouter',
            'de' => '/de/verkaufen-tauschen/{puzzleId}/hinzufuegen',
        ],
        name: 'sellswap_add',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(
        Request $request,
        string $puzzleId,
    ): Response {
        // A puzzle a competition keeps secret answers 404 to everybody but its organisers (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertVisible($puzzleId);

        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        $this->ownedListGuard->assertHoldsOwnPuzzles($request->request->getString('collection_id', $request->query->getString('collection_id')));

        $puzzle = $this->getPuzzleOverview->byId($puzzleId);

        $offer = $this->getSellSwapListItems->offerOf($loggedPlayer->playerId, $puzzleId);
        $isInSellSwapList = $offer !== null;

        // Said before anything is typed: the handler would refuse the finished form
        if ($isInSellSwapList === false && $this->playerRepository->get($loggedPlayer->playerId)->marketplaceBanned) {
            return $this->render(
                $request->headers->get('Turbo-Frame') === 'modal-frame' ? 'sell-swap/modal.html.twig' : 'sell-swap/add_item.html.twig',
                ['puzzle' => $puzzle, 'is_in_sell_swap_list' => false, 'selling_paused' => true],
                new Response(status: $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK),
            );
        }

        // The form is only shown to members adding a new listing - nobody else pays for the events query
        $marketplaceEvents = $loggedPlayer->activeMembership && $isInSellSwapList === false
            ? $this->getMarketplaceEvents->forPlayer($loggedPlayer->playerId)
            : [];

        $formData = new AddToSellSwapListFormData();
        $form = $this->createForm(AddToSellSwapListFormType::class, $formData, [
            'marketplace_events' => $marketplaceEvents,
        ]);
        $form->handleRequest($request);

        // Ended while the form was open: the members' notice stands in place of the form (a flash is lost behind the window)
        if ($form->isSubmitted() && !$loggedPlayer->activeMembership) {
            $form->addError(new FormError($this->translator->trans('sell_swap_list.membership_required.message')));
        }

        // Handle POST - add to sell/swap list
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var AddToSellSwapListFormData $formData */
            $formData = $form->getData();

            assert($formData->listingType !== null);
            assert($formData->condition !== null);

            try {
                $this->messageBus->dispatch(new AddPuzzleToSellSwapList(
                    playerId: $loggedPlayer->playerId,
                    puzzleId: $puzzleId,
                    listingType: $formData->listingType,
                    price: $formData->price,
                    condition: $formData->condition,
                    comment: $formData->comment,
                    publishedOnMarketplace: $formData->publishedOnMarketplace,
                    eventIds: $form->has('eventIds') ? array_values($formData->eventIds) : null,
                ));
            } catch (HandlerFailedException $exception) {
                $refusal = $exception->getPrevious();

                if ($refusal instanceof PuzzleIsOfferedInBox === false) {
                    throw $exception;
                }

                // Offered in a whole box while this form was open: said above it, what was filled in stays
                $form->addError(new FormError($this->refusedOfferWords->of($refusal)));
            }
        }

        if ($form->isSubmitted() && $form->isValid()) {
            // The photos of the seller's copy they ticked - after the listing is saved, never at its cost
            $photoProblem = $this->listingPhotoPublisher->publish(
                $this->listingPhotoPicker->submitted($request),
                $loggedPlayer->playerId,
                $this->getSellSwapListItems->listingIdOf($loggedPlayer->playerId, $puzzleId),
            );
            $savedMessage = $photoProblem === null
                ? $this->translator->trans('sell_swap_list.flash.added')
                : $this->translator->trans('listing_photos.flash.saved_without_photos', ['%reason%' => $this->translator->trans($photoProblem, ['%max%' => ListingPhotoLimits::MAX_PER_LISTING])]);

            // Check if this is a Turbo request
            // A stream only for the modal: Turbo 8 asks for streams on every form, and a full-page form answered
            // with a 200 stream stays on its own page (.claude/rules/frontend.md) - it is redirected below
            if ($request->headers->get('Turbo-Frame') === 'modal-frame' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);
                $context = $request->request->getString('context', 'detail');

                $templateParams = [
                    'puzzle_id' => $puzzleId,
                    'puzzle_statuses' => $puzzleStatuses,
                    'action' => 'added',
                    'message' => $savedMessage,
                    'message_type' => $photoProblem === null ? 'success' : 'warning',
                    'context' => $context,
                    // Note: logged_user is provided by Twig global (RetrieveLoggedUserProfile service)
                ];

                // For collection-detail context, fetch the collection item for full card replacement
                if ($context === 'collection-detail') {
                    $collectionId = $request->request->getString('collection_id');
                    // Handle __system_collection__ marker - treat as null (system collection)
                    $collectionIdForQuery = ($collectionId !== '' && $collectionId !== '__system_collection__') ? $collectionId : null;

                    $collectionItem = $this->getCollectionItems->getByPuzzleIdAndPlayerId(
                        $puzzleId,
                        $loggedPlayer->playerId,
                        $collectionIdForQuery,
                    );

                    $templateParams['item'] = $collectionItem;
                    $templateParams['collection_id'] = $collectionId;
                } elseif ($context === 'unsolved-detail') {
                    // For unsolved-detail context, fetch the unsolved puzzle item
                    $unsolvedItem = $this->getUnsolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $loggedPlayer->playerId);
                    $templateParams['item'] = $unsolvedItem;
                } elseif ($context === 'solved-detail') {
                    // For solved-detail context, fetch the solved puzzle item
                    $solvedItem = $this->getPlayerSolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $loggedPlayer->playerId);
                    $templateParams['item'] = $solvedItem;
                }

                return $this->render('sell-swap/_stream.html.twig', $templateParams);
            }

            // Non-Turbo request: redirect with flash message
            $this->addFlash($photoProblem === null ? 'success' : 'warning', $savedMessage);

            return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
        }

        // Handle GET (or a refused POST) - show modal/form. The "Show on the listing" photos only on the form a member
        // fills in for a new listing (the modal shows no form otherwise)
        $listingPhotos = $loggedPlayer->activeMembership && $isInSellSwapList === false
            ? ListingPhotoPicker::withSubmitted(
                $this->listingPhotoPicker->forNewListing($puzzleId),
                $form->isSubmitted() ? $this->listingPhotoPicker->submitted($request) : null,
            )
            : null;

        $templateParams = [
            'puzzle' => $puzzle,
            'form' => $form,
            'listing_photos' => $listingPhotos,
            'is_in_sell_swap_list' => $isInSellSwapList,
            'offer' => $offer,
            'already_offered' => $offer?->boxName === null
                ? $this->translator->trans('sell_swap_list.already_in_list')
                : $this->refusedOfferWords->of(new PuzzleIsOfferedInBox($puzzleId, $puzzle->puzzleName, $offer->listingId, $offer->boxName)),
            'marketplace_events' => $marketplaceEvents,
            // Somebody who asked to borrow it hears about a sale too late otherwise
            'borrow_asks' => $loggedPlayer->activeMembership && $isInSellSwapList === false
                ? $this->getBorrowRequests->openAsksOfPuzzle($loggedPlayer->playerId, $puzzleId)
                : [],
            // From the address when the window opens, a refused form sends it itself
            'context' => $request->request->getString('context', $request->query->getString('context', 'detail')),
            'collection_id' => $request->request->getString('collection_id', $request->query->getString('collection_id', '')),
        ];

        // Turbo Frame request - return frame content only
        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            return $this->render('sell-swap/modal.html.twig', $templateParams);
        }

        // Non-Turbo request: return full page for progressive enhancement
        return $this->render('sell-swap/add_item.html.twig', $templateParams);
    }
}
