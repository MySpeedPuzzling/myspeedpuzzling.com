<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Messaging;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\MarkMessagesAsRead;
use SpeedPuzzling\Web\Query\GetMarketplaceEvents;
use SpeedPuzzling\Web\Query\GetMessages;
use SpeedPuzzling\Web\Query\GetTransactionRatings;
use SpeedPuzzling\Web\Results\MessagesPage;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Services\AskToBringMessage;
use SpeedPuzzling\Web\Services\MercureTopicCollector;
use SpeedPuzzling\Web\Services\MessageRecipients;
use SpeedPuzzling\Web\Services\Messaging\OffersInChats;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ChatOffer;
use SpeedPuzzling\Web\Value\ConversationStatus;
use SpeedPuzzling\Web\Value\PrefetchRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ConversationDetailController extends AbstractController
{
    public function __construct(
        readonly private ConversationRepository $conversationRepository,
        readonly private GetMessages $getMessages,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private MercureTopicCollector $mercureTopicCollector,
        readonly private GetTransactionRatings $getTransactionRatings,
        readonly private GetMarketplaceEvents $getMarketplaceEvents,
        readonly private ClockInterface $clock,
        readonly private MessageRecipients $messageRecipients,
        readonly private AskToBringMessage $askToBringMessage,
        readonly private OffersInChats $offersInChats,
        readonly private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    #[Route(
        path: '/{_locale}/messages/{conversationId}',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        name: 'conversation_detail',
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $conversationId, Request $request): Response
    {
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        $conversation = $this->conversationRepository->get($conversationId);

        // Verify current user is a participant
        $isInitiator = $conversation->initiator?->id->toString() === $loggedPlayer->playerId;
        $isRecipient = $conversation->recipient?->id->toString() === $loggedPlayer->playerId;

        if (!$isInitiator && !$isRecipient) {
            throw $this->createAccessDeniedException();
        }

        // "New message" to somebody they already talk to, opened in the window (StartConversationController redirects here):
        // an empty frame, dynamic_modal_controller.js goes on to this page. Nobody has seen the messages yet
        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            return new Response('<turbo-frame id="modal-frame"></turbo-frame>');
        }

        $otherPlayer = $isInitiator ? $conversation->recipient : $conversation->initiator;
        assert($otherPlayer !== null);

        $messagesPage = new MessagesPage(messages: [], hasOlderMessages: false);
        if ($conversation->status === ConversationStatus::Accepted) {
            $messagesPage = $this->getMessages->forConversation($conversationId, $loggedPlayer->playerId);

            // Mark messages as read - not on a prefetch: nobody has opened the conversation yet
            if (!PrefetchRequest::is($request)) {
                $this->messageBus->dispatch(new MarkMessagesAsRead(
                    conversationId: $conversationId,
                    playerId: $loggedPlayer->playerId,
                ));
            }
        } elseif (in_array($conversation->status, [ConversationStatus::Pending, ConversationStatus::Ignored], true)) {
            // Both parties can see messages, but do NOT mark as read for recipient
            $messagesPage = $this->getMessages->forConversation($conversationId, $loggedPlayer->playerId);
        }

        $puzzleContext = null;
        if ($conversation->puzzle !== null) {
            $offer = new ChatOffer(
                $conversation->sellSwapListItem?->id->toString(),
                $conversation->puzzle->id->toString(),
                $conversation->boxName,
                $conversation->sellSwapListItem?->player->id->toString() === $loggedPlayer->playerId,
            );
            // A competition may keep the picture secret long after the listing was written about. A box leaves such a puzzle
            // out by itself
            $imageHidden = $conversation->boxName === null && $conversation->puzzle->isImageHiddenAt($this->clock->now());
            // Hidden altogether: as on the marketplace, only the listing's seller still reads what it is
            $isSecret = $this->offersInChats->secretAmong([$offer], $loggedPlayer->playerId) !== [];
            $box = $isSecret ? null : $this->offersInChats->boxesAmong([$offer])[0] ?? null;
            $isPuzzleShown = $isSecret === false && $box === null;
            $imageHidden = $imageHidden || $isSecret;
            $puzzleContext = [
                'id' => $isPuzzleShown ? $conversation->puzzle->id->toString() : null,
                'name' => $isSecret ? null : $box->name ?? $conversation->puzzle->name,
                'image' => $imageHidden ? null : ($box === null ? $conversation->puzzle->image : $box->picture()),
                'imageRatio' => $imageHidden || $box !== null ? null : $conversation->puzzle->imageRatio,
                'imageHidden' => $imageHidden,
                'piecesCount' => $isPuzzleShown ? $conversation->puzzle->piecesCount : null,
                'box' => $box,
            ];

            if ($isPuzzleShown && $conversation->puzzle->manufacturer !== null) {
                $puzzleContext['manufacturerName'] = $conversation->puzzle->manufacturer->name;
            }

            if ($conversation->sellSwapListItem !== null) {
                $puzzleContext['listingType'] = $conversation->sellSwapListItem->listingType->value;
                $puzzleContext['price'] = $conversation->sellSwapListItem->price;
                $puzzleContext['condition'] = $conversation->sellSwapListItem->condition->value;
                $puzzleContext['itemId'] = $conversation->sellSwapListItem->id->toString();
                $puzzleContext['reserved'] = $conversation->sellSwapListItem->reserved;

                $sellerSettings = $conversation->sellSwapListItem->player->sellSwapListSettings;
                if ($sellerSettings !== null) {
                    $puzzleContext['currency'] = $sellerSettings->customCurrency ?? ($sellerSettings->currency !== 'custom' ? $sellerSettings->currency : null);
                }
            }
        }

        $this->mercureTopicCollector->addTopic('/messages/' . $conversationId . '/user/' . $loggedPlayer->playerId);
        $this->mercureTopicCollector->addTopic('/conversation/' . $conversationId . '/read/' . $loggedPlayer->playerId);
        $this->mercureTopicCollector->addTopic('/conversation/' . $conversationId . '/typing');

        $isSeller = $conversation->sellSwapListItem !== null
            && $conversation->sellSwapListItem->player->id->toString() === $loggedPlayer->playerId;

        // "Bring to event" (docs/features/marketplace/11-events.md): the seller's marketplace events for this listing -
        // one query, only for a member seller of a published listing
        $bringToEvent = [];
        if ($isSeller && $loggedPlayer->activeMembership && $conversation->sellSwapListItem->publishedOnMarketplace) {
            $bringToEvent = $this->getMarketplaceEvents->forListingSeller(
                sellerId: $loggedPlayer->playerId,
                listItemId: $conversation->sellSwapListItem->id->toString(),
                otherPlayerId: $otherPlayer->id->toString(),
            );
        }

        $ratingInfo = null;
        if ($conversation->puzzle !== null && $conversation->sellSwapListItem === null) {
            $initiator = $conversation->initiator;
            $recipient = $conversation->recipient;

            if ($initiator !== null && $recipient !== null) {
                $ratingInfo = $this->getTransactionRatings->forConversation(
                    puzzleId: $conversation->puzzle->id->toString(),
                    playerAId: $initiator->id->toString(),
                    playerBId: $recipient->id->toString(),
                    viewerId: $loggedPlayer->playerId,
                );
            }
        }

        // "Ask to bring it" (?event=) on an offer they already talk about - once sent, a reload does not write it again
        $prefillMessage = $conversation->sellSwapListItem !== null
            ? $this->askToBringMessage->write($request, $loggedPlayer, $conversation->sellSwapListItem)
            : null;

        foreach ($messagesPage->messages as $message) {
            if ($message->isOwnMessage && $message->content === $prefillMessage) {
                $prefillMessage = null;
            }
        }

        return $this->render('messaging/conversation_detail.html.twig', [
            'conversation' => $conversation,
            'messages' => $messagesPage->messages,
            'has_older_messages' => $messagesPage->hasOlderMessages,
            'oldest_message_id' => $messagesPage->oldestMessageId(),
            'other_player' => $this->messageRecipients->ofConversation($conversation, $otherPlayer, $loggedPlayer->playerId),
            // Named here all the same, but their card would say "not available"
            'other_player_is_private' => $otherPlayer->isPrivate && $this->privateProfileAccess->isRevealed($otherPlayer->id->toString()) === false,
            'is_recipient' => $isRecipient,
            'puzzle_context' => $puzzleContext,
            'is_seller' => $isSeller,
            'bring_to_event' => $bringToEvent,
            'rating_info' => $ratingInfo,
            'prefill_message' => $prefillMessage,
        ]);
    }
}
