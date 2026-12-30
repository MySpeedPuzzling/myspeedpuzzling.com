<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Messaging;

use Doctrine\DBAL\Exception as DbalException;
use SpeedPuzzling\Web\Exceptions\ConversationNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\SendMessage;
use SpeedPuzzling\Web\Message\StartConversation;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Results\RefusedFirstMessage;
use SpeedPuzzling\Web\Services\AskToBringMessage;
use SpeedPuzzling\Web\Services\FirstMessageAnswer;
use SpeedPuzzling\Web\Services\FirstMessageRefusals;
use SpeedPuzzling\Web\Services\MessageRecipients;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\FirstMessageRefusal;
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
        readonly private FirstMessageRefusals $firstMessageRefusals,
        readonly private FirstMessageAnswer $firstMessageAnswer,
        readonly private TranslatorInterface $translator,
        readonly private ConversationRepository $conversationRepository,
        readonly private PlayerRepository $playerRepository,
        readonly private AskToBringMessage $askToBringMessage,
        readonly private GetSellSwapListItems $getSellSwapListItems,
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
        $words = $request->isMethod('POST') ? trim($request->request->getString('message')) : null;

        try {
            return $this->answer($request, $sellSwapListItemId, $words);
        } catch (SellSwapListItemNotFound | PuzzleNotFound | PlayerNotFound $gone) {
            // Opened, it is not found. Sold, taken back or hidden while somebody wrote about it, the words stay
            return $words !== null && $words !== ''
                ? $this->firstMessageAnswer->gone($request, FirstMessageRefusal::OfferGone)
                : throw $gone;
        }
    }

    private function answer(Request $request, string $sellSwapListItemId, null|string $words): Response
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
            } elseif ($isModal || $words !== null) {
                return $this->firstMessageAnswer->gone($request, FirstMessageRefusal::NotReserved);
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
        if ($existingConversation !== null && $words === null) {
            return $this->redirectToRoute('conversation_detail', array_filter([
                'conversationId' => $existingConversation->id->toString(),
                'event' => $this->askToBringMessage->eventId($request),
            ]));
        }

        // The offer of a puzzle still hidden, alone or in its box, is its seller's alone, as on the marketplace
        // (SecretPuzzlesOnLists) - a conversation that already is stays open (above)
        if (($existingConversation === null || $sellSwapListItem->boxName !== null) && $sellSwapListItem->player->id->toString() !== $loggedPlayer->playerId && $this->getSellSwapListItems->isItsSellersAlone($sellSwapListItem->id->toString())) {
            throw new SellSwapListItemNotFound();
        }

        $refused = match (true) {
            $words === '' => new RefusedFirstMessage(FirstMessageRefusal::Empty),
            $existingConversation !== null => $this->firstMessageRefusals->in($existingConversation, $loggedPlayerEntity),
            default => $this->firstMessageRefusals->before($loggedPlayerEntity, $recipientEntity, aboutOffer: true),
        };

        if ($words === null) {
            // "Ask to bring it" (?event=): the request written for the buyer, who can still edit it
            return $this->firstMessageAnswer->form($request, $recipient, $refused, $sellSwapListItem, $puzzle, $this->askToBringMessage->write($request, $loggedPlayer, $sellSwapListItem));
        }

        if ($refused !== null) {
            return $this->firstMessageAnswer->form($request, $recipient, $refused, $sellSwapListItem, $puzzle);
        }

        try {
            // Their conversation began while this one wrote its first message
            $this->messageBus->dispatch($existingConversation !== null
                ? new SendMessage(
                    conversationId: $existingConversation->id->toString(),
                    senderId: $loggedPlayer->playerId,
                    content: $words,
                )
                : new StartConversation(
                    initiatorId: $loggedPlayer->playerId,
                    recipientId: $recipientId,
                    initialMessage: $words,
                    sellSwapListItemId: $sellSwapListItemId,
                    puzzleId: $sellSwapListItem->puzzle->id->toString(),
                ));
        } catch (ConversationNotFound) {
            // Deleted this very moment: sent again, it begins a new one
            return $this->firstMessageAnswer->form($request, $recipient, new RefusedFirstMessage(FirstMessageRefusal::Failed), $sellSwapListItem, $puzzle);
        } catch (HandlerFailedException | DbalException $exception) {
            // Bare from the database: refused only when all was written, after the handler (doctrine_transaction)
            return $this->firstMessageAnswer->form($request, $recipient, $this->firstMessageRefusals->after($exception, $loggedPlayerEntity, $recipientEntity), $sellSwapListItem, $puzzle);
        }

        // From the window only: the full page answered with a stream stays on its form (.claude/rules/frontend.md)
        if ($isModal && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('messaging/_start_conversation_stream.html.twig', [
                'message' => $this->translator->trans($existingConversation !== null ? 'messaging.sent_status' : 'messaging.request_sent'),
            ]);
        }

        if ($existingConversation === null) {
            $this->addFlash('success', $this->translator->trans('messaging.request_sent'));
            $existingConversation = $this->conversationRepository->findActiveByPlayersAndListing($loggedPlayerEntity, $recipientEntity, $sellSwapListItem);
        }

        return $existingConversation === null
            ? $this->redirectToRoute('conversations_list')
            : $this->redirectToRoute('conversation_detail', ['conversationId' => $existingConversation->id->toString()]);
    }
}
