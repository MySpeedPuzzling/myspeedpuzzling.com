<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SellSwap;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\FormData\AddToSellSwapListFormData;
use SpeedPuzzling\Web\FormType\AddToSellSwapListFormType;
use SpeedPuzzling\Web\Message\EditSellSwapListItem;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetMarketplaceEvents;
use SpeedPuzzling\Web\Query\GetOfferedBoxes;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\GoneListingAnswer;
use SpeedPuzzling\Web\Services\ListingPhotos\ListingPhotoPicker;
use SpeedPuzzling\Web\Services\ListingPhotos\ListingPhotoPublisher;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WholeBoxOfferAnswer;
use SpeedPuzzling\Web\Value\ListingPhotoLimits;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

final class EditSellSwapListItemController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private SellSwapListItemRepository $sellSwapListItemRepository,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GoneListingAnswer $goneListingAnswer,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private GetUnsolvedPuzzles $getUnsolvedPuzzles,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetMarketplaceEvents $getMarketplaceEvents,
        readonly private GetSellSwapListItems $getSellSwapListItems,
        readonly private ListingPhotoPicker $listingPhotoPicker,
        readonly private ListingPhotoPublisher $listingPhotoPublisher,
        readonly private GetOfferedBoxes $getOfferedBoxes,
        readonly private WholeBoxOfferAnswer $wholeBoxOfferAnswer,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws SellSwapListItemNotFound
     */
    #[Route(
        path: [
            'cs' => '/upravit-polozku-prodej-vymena/{itemId}',
            'en' => '/en/edit-sell-swap-item/{itemId}',
            'es' => '/es/editar-articulo-venta-intercambio/{itemId}',
            'ja' => '/ja/売買アイテムを編集/{itemId}',
            'fr' => '/fr/modifier-article-vente-echange/{itemId}',
            'de' => '/de/verkaufs-tausch-artikel-bearbeiten/{itemId}',
        ],
        name: 'edit_sell_swap_list_item',
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $itemId): Response
    {
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        try {
            $item = $this->sellSwapListItemRepository->get($itemId);
        } catch (SellSwapListItemNotFound $exception) {
            if ($request->isMethod('POST') === false && GoneListingAnswer::isWindow($request) === false) {
                throw $exception;
            }

            return $this->goneListingAnswer->respond($request, $loggedPlayer->playerId);
        }

        // Only allow editing own items
        if ($item->player->id->toString() !== $loggedPlayer->playerId) {
            throw $this->createAccessDeniedException();
        }

        $inWindow = $request->headers->get('Turbo-Frame') === 'modal-frame';

        // Membership required. The window says so itself (the members' notice in place of the form), it swallows a flash
        if ($loggedPlayer->activeMembership === false && $inWindow === false && $request->isMethod('POST') === false) {
            $this->addFlash('warning', $this->translator->trans('sell_swap_list.membership_required.message'));

            return $this->redirectToRoute('sell_swap_list_detail', ['playerId' => $loggedPlayer->playerId]);
        }

        $formData = new AddToSellSwapListFormData();
        $formData->listingType = $item->listingType;
        $formData->price = $item->price;
        $formData->condition = $item->condition;
        $formData->comment = $item->comment;
        $formData->publishedOnMarketplace = $item->publishedOnMarketplace;

        // Marketplace events the seller goes to, each with whether this listing is marked for it - one query
        $marketplaceEvents = [];
        foreach ($this->getMarketplaceEvents->forListingSeller($loggedPlayer->playerId, $itemId) as $listingEvent) {
            $marketplaceEvents[] = $listingEvent->event;

            if ($listingEvent->bringing) {
                $formData->eventIds[] = $listingEvent->event->competitionId;
            }
        }

        $form = $this->createForm(AddToSellSwapListFormType::class, $formData, [
            'marketplace_events' => $marketplaceEvents,
        ]);
        $form->handleRequest($request);

        // Ended while the form was open: said above it, and what was filled in stays
        if ($form->isSubmitted() && $loggedPlayer->activeMembership === false) {
            $form->addError(new FormError($this->translator->trans('sell_swap_list.membership_required.message')));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->messageBus->dispatch(
                    new EditSellSwapListItem(
                        sellSwapListItemId: $itemId,
                        playerId: $loggedPlayer->playerId,
                        listingType: $formData->listingType,
                        price: $formData->price,
                        condition: $formData->condition,
                        comment: $formData->comment,
                        publishedOnMarketplace: $formData->publishedOnMarketplace,
                        eventIds: $form->has('eventIds') ? array_values($formData->eventIds) : null,
                    ),
                );
            } catch (SellSwapListItemNotFound) {
                // The listing was sold, swapped or removed at this very moment
                return $this->goneListingAnswer->respond($request, $loggedPlayer->playerId);
            }

            // The photos of the seller's copy they ticked - after the listing is saved, never at its cost
            $photoProblem = $this->listingPhotoPublisher->publish(
                $this->listingPhotoPicker->submitted($request),
                $loggedPlayer->playerId,
                $itemId,
            );
            $savedMessage = $photoProblem === null
                ? $this->translator->trans('sell_swap_list.flash.item_updated')
                : $this->translator->trans('listing_photos.flash.saved_without_photos', ['%reason%' => $this->translator->trans($photoProblem, ['%max%' => ListingPhotoLimits::MAX_PER_LISTING])]);

            // A stream only for the modal: Turbo 8 asks for streams on every form, and a full-page form answered
            // with a 200 stream stays on its own page (.claude/rules/frontend.md) - it is redirected below
            if ($inWindow && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                $context = $request->request->getString('context', 'detail');

                if (WholeBoxOfferAnswer::isFor($item->boxName, $context)) {
                    return $this->wholeBoxOfferAnswer->respond($savedMessage, $photoProblem === null ? 'success' : 'warning');
                }

                $puzzleId = $item->puzzle->id->toString();
                $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);

                $templateParams = [
                    'puzzle_id' => $puzzleId,
                    'puzzle_statuses' => $puzzleStatuses,
                    'message' => $savedMessage,
                    'message_type' => $photoProblem === null ? 'success' : 'warning',
                    'context' => $context,
                ];

                if ($context === 'collection-detail') {
                    $collectionId = $request->request->getString('collection_id');
                    $collectionIdForQuery = ($collectionId !== '' && $collectionId !== '__system_collection__') ? $collectionId : null;

                    $collectionItem = $this->getCollectionItems->getByPuzzleIdAndPlayerId(
                        $puzzleId,
                        $loggedPlayer->playerId,
                        $collectionIdForQuery,
                    );

                    $templateParams['item'] = $collectionItem;
                    $templateParams['collection_id'] = $collectionId;
                } elseif ($context === 'unsolved-detail') {
                    $unsolvedItem = $this->getUnsolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $loggedPlayer->playerId);
                    $templateParams['item'] = $unsolvedItem;
                } elseif ($context === 'solved-detail') {
                    $solvedItem = $this->getPlayerSolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $loggedPlayer->playerId);
                    $templateParams['item'] = $solvedItem;
                } elseif ($context === 'list') {
                    // The seller's own list: the card again, with its price, photos and badges as saved
                    $templateParams['item'] = $this->getSellSwapListItems->byItemId($itemId);
                    $templateParams['settings'] = $item->player->sellSwapListSettings;
                }

                return $this->render('sell-swap/_stream.html.twig', $templateParams);
            }

            $this->addFlash($photoProblem === null ? 'success' : 'warning', $savedMessage);

            return $this->redirectToRoute('sell_swap_list_detail', ['playerId' => $loggedPlayer->playerId]);
        }

        // "Show on the listing": the photos of the seller's copy, ticked as the listing shows them (or as just submitted)
        $listingPhotos = ListingPhotoPicker::withSubmitted(
            $this->listingPhotoPicker->forListing($item),
            $form->isSubmitted() ? $this->listingPhotoPicker->submitted($request) : null,
        );

        $box = $item->boxName === null ? null : $this->getOfferedBoxes->ofOffers([$itemId])[$itemId] ?? null;
        $templateParams = [
            'form' => $form,
            'item' => $item,
            'box' => $box,
            'marketplace_events' => $marketplaceEvents,
            'listing_photos' => $listingPhotos,
            // From the address when the window opens, a refused form sends it itself
            'context' => $request->request->getString('context', $request->query->getString('context', 'detail')),
            'collection_id' => $request->request->getString('collection_id', $request->query->getString('collection_id', '')),
        ];

        if ($inWindow) {
            return $this->render('sell-swap/edit_modal.html.twig', $templateParams);
        }

        return $this->render('sell-swap/edit_item.html.twig', [
            'form' => $form,
            'item' => $item,
            'box' => $box,
            'marketplace_events' => $marketplaceEvents,
            'listing_photos' => $listingPhotos,
            'cancelUrl' => $this->generateUrl('sell_swap_list_detail', ['playerId' => $loggedPlayer->playerId]),
        ]);
    }
}
