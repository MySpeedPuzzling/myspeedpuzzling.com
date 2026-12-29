<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Messaging;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\ConversationNotFound;
use SpeedPuzzling\Web\Exceptions\ConversationRequestAlreadyPending;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\SendMessage;
use SpeedPuzzling\Web\Message\StartConversation;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\AskToBringMessage;
use SpeedPuzzling\Web\Services\MessageRecipients;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

final class StartMarketplaceConversationController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private SellSwapListItemRepository $sellSwapListItemRepository,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private MessageRecipients $messageRecipients,
        readonly private TranslatorInterface $translator,
        readonly private ConversationRepository $conversationRepository,
        readonly private PlayerRepository $playerRepository,
        readonly private AskToBringMessage $askToBringMessage,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/{_locale}/messages/new/offer/{sellSwapListItemId}',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        name: 'start_marketplace_conversation',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $sellSwapListItemId): Response
    {
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        $sellSwapListItem = $this->sellSwapListItemRepository->get($sellSwapListItemId);
        $puzzle = $this->getPuzzleOverview->byId($sellSwapListItem->puzzle->id->toString());
        $recipientId = $sellSwapListItem->player->id->toString();
        $recipient = $this->messageRecipients->ofOffer($this->getPlayerProfile->byId($recipientId));
        $isModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        // When the seller opens the conversation link, redirect to conversation with the reservee
        if ($recipientId === $loggedPlayer->playerId) {
            if ($sellSwapListItem->reservedForPlayerId !== null) {
                $recipientId = $sellSwapListItem->reservedForPlayerId->toString();
                $recipient = $this->messageRecipients->ofOffer($this->getPlayerProfile->byId($recipientId));
            } else {
                $this->addFlash('warning', $this->translator->trans('messaging.cannot_contact_yourself'));

                return $this->redirectToRoute('conversations_list');
            }
        }

        $loggedPlayerEntity = $this->playerRepository->get($loggedPlayer->playerId);
        $recipientEntity = $this->playerRepository->get($recipientId);

        $existingConversation = $this->conversationRepository->findActiveByPlayersAndListing(
            $loggedPlayerEntity,
            $recipientEntity,
            $sellSwapListItem,
        );

        // They already talk: the message belongs to that conversation, which has a page of its own. The window goes on
        // to it too (ConversationDetailController answers it with an empty frame)
        if ($existingConversation !== null) {
            $conversationId = $existingConversation->id->toString();
            $messageContent = $request->isMethod('POST') ? trim($request->request->getString('message')) : '';

            // Their conversation began while this one wrote its first message
            if ($messageContent !== '') {
                try {
                    $this->messageBus->dispatch(new SendMessage(
                        conversationId: $conversationId,
                        senderId: $loggedPlayer->playerId,
                        content: $messageContent,
                    ));
                } catch (ConversationNotFound) {
                    // Deleted between loading this page and sending.
                    $this->addFlash('warning', $this->translator->trans('messaging.conversation_unavailable'));

                    return $this->redirectToRoute('conversations_list');
                }

                if ($isModal && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                    $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                    return $this->render('messaging/_start_conversation_stream.html.twig', [
                        'message' => $this->translator->trans('messaging.sent_status'),
                    ]);
                }
            }

            return $this->redirectToRoute('conversation_detail', array_filter([
                'conversationId' => $conversationId,
                'event' => $request->isMethod('GET') ? $this->askToBringMessage->eventId($request) : null,
            ]));
        }

        // The offer of a puzzle still hidden is its seller's alone, as on the marketplace (SecretPuzzlesOnLists) - a
        // conversation that already is stays open (above)
        $hiddenUntil = $sellSwapListItem->puzzle->hideUntil;

        if ($hiddenUntil !== null && $hiddenUntil > $this->clock->now() && $sellSwapListItem->player->id->toString() !== $loggedPlayer->playerId) {
            throw new SellSwapListItemNotFound();
        }

        $templateParams = [
            'recipient' => $recipient,
            'sell_swap_list_item' => $sellSwapListItem,
            'puzzle' => $puzzle,
            // "Ask to bring it" (?event=): the request written for the buyer, who can still edit it
            'prefill_message' => $request->isMethod('GET') ? $this->askToBringMessage->write($request, $loggedPlayer, $sellSwapListItem) : null,
        ];

        if ($request->isMethod('POST')) {
            $messageContent = trim($request->request->getString('message'));
            $refused = new Response(status: $isModal ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);

            if ($messageContent === '') {
                $this->addFlash('danger', $this->translator->trans('messaging.message_empty'));

                return $this->render(
                    $isModal ? 'messaging/start_marketplace_conversation_modal.html.twig' : 'messaging/start_conversation.html.twig',
                    $templateParams,
                    $refused,
                );
            }

            try {
                $this->messageBus->dispatch(new StartConversation(
                    initiatorId: $loggedPlayer->playerId,
                    recipientId: $recipientId,
                    initialMessage: $messageContent,
                    sellSwapListItemId: $sellSwapListItemId,
                    puzzleId: $sellSwapListItem->puzzle->id->toString(),
                ));

                // From the window only: the full page answered with a stream stays on its form (.claude/rules/frontend.md)
                if ($isModal && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                    $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                    return $this->render('messaging/_start_conversation_stream.html.twig', [
                        'message' => $this->translator->trans('messaging.request_sent'),
                    ]);
                }

                $this->addFlash('success', $this->translator->trans('messaging.request_sent'));
                $conversation = $this->conversationRepository->findActiveByPlayersAndListing($loggedPlayerEntity, $recipientEntity, $sellSwapListItem);

                return $conversation === null
                    ? $this->redirectToRoute('conversations_list')
                    : $this->redirectToRoute('conversation_detail', ['conversationId' => $conversation->id->toString()]);
            } catch (HandlerFailedException $exception) {
                $realException = $exception->getPrevious();

                if ($realException instanceof ConversationRequestAlreadyPending) {
                    $this->addFlash('warning', $this->translator->trans('messaging.pending_request_exists'));

                    return $this->redirectToRoute('conversations_list');
                } else {
                    $this->addFlash('danger', $this->translator->trans('messaging.send_failed'));
                }

                return $this->render(
                    $isModal ? 'messaging/start_marketplace_conversation_modal.html.twig' : 'messaging/start_conversation.html.twig',
                    $templateParams,
                    $refused,
                );
            }
        }

        return $this->render(
            $isModal ? 'messaging/start_marketplace_conversation_modal.html.twig' : 'messaging/start_conversation.html.twig',
            $templateParams,
        );
    }
}
