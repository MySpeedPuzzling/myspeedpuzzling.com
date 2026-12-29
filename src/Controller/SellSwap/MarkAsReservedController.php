<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SellSwap;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\FormData\MarkAsReservedFormData;
use SpeedPuzzling\Web\FormType\MarkAsReservedFormType;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\MarkListingAsReserved;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetConversationPartnersForListing;
use SpeedPuzzling\Web\Query\GetFavoritePlayers;
use SpeedPuzzling\Web\Query\GetMarketplaceListings;
use SpeedPuzzling\Web\Query\GetOfferedBoxes;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\GoneListingAnswer;
use SpeedPuzzling\Web\Services\PlayerCodeField;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WholeBoxOfferAnswer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

final class MarkAsReservedController extends AbstractController
{
    public function __construct(
        readonly private SellSwapListItemRepository $sellSwapListItemRepository,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GoneListingAnswer $goneListingAnswer,
        readonly private PlayerCodeField $playerCodeField,
        readonly private GetFavoritePlayers $getFavoritePlayers,
        readonly private GetConversationPartnersForListing $getConversationPartnersForListing,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private GetUnsolvedPuzzles $getUnsolvedPuzzles,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetSellSwapListItems $getSellSwapListItems,
        readonly private GetMarketplaceListings $getMarketplaceListings,
        readonly private ClockInterface $clock,
        readonly private GetOfferedBoxes $getOfferedBoxes,
        readonly private WholeBoxOfferAnswer $wholeBoxOfferAnswer,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/prodat-vymenit/{itemId}/rezervovat',
            'en' => '/en/sell-swap/{itemId}/reserve',
            'es' => '/es/vender-intercambiar/{itemId}/reservar',
            'ja' => '/ja/sell-swap/{itemId}/reserve',
            'fr' => '/fr/vendre-echanger/{itemId}/reserver',
            'de' => '/de/verkaufen-tauschen/{itemId}/reservieren',
        ],
        name: 'sell_swap_mark_reserved',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(
        Request $request,
        string $itemId,
    ): Response {
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        // "To this puzzler" of a conversation sends the player's id, without a window
        $reservedForPlayerId = $request->request->getString('reservedForPlayerId');

        try {
            $sellSwapListItem = $this->sellSwapListItemRepository->get($itemId);
        } catch (SellSwapListItemNotFound $exception) {
            if ($request->isMethod('POST') === false && GoneListingAnswer::isWindow($request) === false) {
                throw $exception;
            }

            return $this->goneListingAnswer->respond($request, $loggedPlayer->playerId, $reservedForPlayerId !== '' ? $request->headers->get('referer') : null);
        }

        // Verify ownership
        if ($sellSwapListItem->player->id->toString() !== $loggedPlayer->playerId) {
            throw $this->createAccessDeniedException();
        }

        // Direct POST with reservedForPlayerId (from conversation "to this puzzler" button)
        if ($request->isMethod('POST') && $reservedForPlayerId !== '') {
            $this->messageBus->dispatch(
                new MarkListingAsReserved(
                    sellSwapListItemId: $itemId,
                    playerId: $loggedPlayer->playerId,
                    reservedForPlayerId: $reservedForPlayerId,
                ),
            );

            $context = $request->request->getString('context');

            // For conversation detail page, replace listing action buttons via turbo stream
            if ($context === 'conversation' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                $otherPlayerId = $request->request->getString('other_player_id');
                $message = $this->translator->trans('sell_swap_list.reserved.success');

                return new Response(
                    $this->renderView('messaging/_conversation_listing_actions_stream.html.twig', [
                        'message' => $message,
                        'puzzle_context' => [
                            'itemId' => $itemId,
                            'name' => $sellSwapListItem->puzzle->name,
                            'image' => $sellSwapListItem->puzzle->isImageHiddenAt($this->clock->now()) ? null : $sellSwapListItem->puzzle->image,
                            'reserved' => true,
                        ],
                        'other_player' => [
                            'id' => $otherPlayerId,
                        ],
                    ]),
                    Response::HTTP_OK,
                    ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
                );
            }

            $this->addFlash('success', $this->translator->trans('sell_swap_list.reserved.success'));

            $referer = $request->headers->get('referer');
            if ($referer !== null && $referer !== '') {
                return $this->redirect($referer);
            }

            return $this->redirectToRoute('sell_swap_list_detail', ['playerId' => $loggedPlayer->playerId]);
        }

        $formData = new MarkAsReservedFormData();
        $form = $this->createForm(MarkAsReservedFormType::class, $formData);
        $form->handleRequest($request);
        $this->playerCodeField->refuseUnknownCode($form->get('reservedForInput'));

        // Handle form POST
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var MarkAsReservedFormData $formData */
            $formData = $form->getData();

            try {
                $this->messageBus->dispatch(new MarkListingAsReserved(
                    sellSwapListItemId: $itemId,
                    playerId: $loggedPlayer->playerId,
                    reservedForInput: $formData->reservedForInput,
                ));
            } catch (SellSwapListItemNotFound) {
                // The listing was sold, swapped or removed while this form was open.
                return $this->goneListingAnswer->respond($request, $loggedPlayer->playerId);
            }

            // From the window only: Turbo asks for a stream on every form, and the full page answered with one stays on its
            // filled-in form (.claude/rules/frontend.md) - it is redirected below
            if ($request->headers->get('Turbo-Frame') === 'modal-frame' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                $context = $request->request->getString('context', 'detail');
                $message = $this->translator->trans('sell_swap_list.reserved.success');

                if (WholeBoxOfferAnswer::isFor($sellSwapListItem->boxName, $context)) {
                    return $this->wholeBoxOfferAnswer->respond($message);
                }

                $puzzleId = $sellSwapListItem->puzzle->id->toString();

                // For sell-swap list page, replace the card with updated data
                if ($context === 'list') {
                    $updatedItem = $this->getSellSwapListItems->byItemId($itemId);

                    return new Response(
                        $this->renderView('sell-swap/_mark_reserved_stream.html.twig', [
                            'message' => $message,
                            'context' => 'list',
                            'item' => $updatedItem,
                            'settings' => $sellSwapListItem->player->sellSwapListSettings,
                        ]),
                        Response::HTTP_OK,
                        ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
                    );
                }

                // For marketplace page, replace the card with updated data
                if ($context === 'marketplace') {
                    $marketplaceItem = $this->getMarketplaceListings->byItemId($itemId, $loggedPlayer->playerId);

                    return new Response(
                        $this->renderView('sell-swap/_mark_reserved_stream.html.twig', [
                            'message' => $message,
                            'context' => 'marketplace',
                            'marketplace_item' => $marketplaceItem,
                        ]),
                        Response::HTTP_OK,
                        ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
                    );
                }

                // For conversation detail page, replace listing action buttons
                if ($context === 'conversation') {
                    $otherPlayerId = $request->request->getString('other_player_id');

                    return new Response(
                        $this->renderView('messaging/_conversation_listing_actions_stream.html.twig', [
                            'message' => $message,
                            'close_modal' => true,
                            'puzzle_context' => [
                                'itemId' => $itemId,
                                'name' => $sellSwapListItem->puzzle->name,
                                'image' => $sellSwapListItem->puzzle->isImageHiddenAt($this->clock->now()) ? null : $sellSwapListItem->puzzle->image,
                                'reserved' => true,
                            ],
                            'other_player' => [
                                'id' => $otherPlayerId,
                            ],
                        ]),
                        Response::HTTP_OK,
                        ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
                    );
                }

                // For puzzle detail and library pages, use targeted stream replacements
                $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);

                $templateParams = [
                    'puzzle_id' => $puzzleId,
                    'puzzle_statuses' => $puzzleStatuses,
                    'message' => $message,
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
                }

                return $this->render('sell-swap/_stream.html.twig', $templateParams);
            }

            // The full page: redirect with flash message
            $this->addFlash('success', $this->translator->trans('sell_swap_list.reserved.success'));

            return $this->redirectToRoute('sell_swap_list_detail', ['playerId' => $loggedPlayer->playerId]);
        }

        // Handle GET - show modal/form
        $favoritePlayers = $this->getFavoritePlayers->forPlayerId($loggedPlayer->playerId);
        $conversationPartners = $this->getConversationPartnersForListing->forListingAndSeller($itemId, $loggedPlayer->playerId);

        $templateParams = [
            'item_id' => $itemId,
            'puzzle' => $sellSwapListItem->puzzle,
            'box' => $sellSwapListItem->boxName === null ? null : $this->getOfferedBoxes->ofOffers([$itemId])[$itemId] ?? null,
            'form' => $form,
            'favorite_players' => $favoritePlayers,
            'conversation_partners' => $conversationPartners,
            // From the address when the window opens, a refused form sends it itself
            'context' => $request->request->getString('context', $request->query->getString('context', 'detail')),
            'collection_id' => $request->request->getString('collection_id', $request->query->getString('collection_id', '')),
            'other_player_id' => $request->request->getString('other_player_id', $request->query->getString('other_player_id', '')),
        ];

        // Turbo Frame request - return frame content only
        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            return $this->render('sell-swap/mark_reserved_modal.html.twig', $templateParams);
        }

        // Non-Turbo request: return full page for progressive enhancement
        return $this->render('sell-swap/mark_reserved.html.twig', $templateParams);
    }
}
