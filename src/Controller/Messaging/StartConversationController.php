<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Messaging;

use Doctrine\DBAL\Exception as DbalException;
use SpeedPuzzling\Web\Exceptions\ConversationNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\SendMessage;
use SpeedPuzzling\Web\Message\StartConversation;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\RefusedFirstMessage;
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

final class StartConversationController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private MessageRecipients $messageRecipients,
        readonly private FirstMessageRefusals $firstMessageRefusals,
        readonly private FirstMessageAnswer $firstMessageAnswer,
        readonly private TranslatorInterface $translator,
        readonly private ConversationRepository $conversationRepository,
        readonly private PlayerRepository $playerRepository,
    ) {
    }

    #[Route(
        path: '/{_locale}/messages/new/{recipientId}',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        name: 'start_conversation',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $recipientId): Response
    {
        $words = $request->isMethod('POST') ? trim($request->request->getString('message')) : null;

        try {
            return $this->answer($request, $recipientId, $words);
        } catch (PlayerNotFound $gone) {
            // Opened, they are not found. Gone while somebody wrote to them, the words stay
            return $words !== null && $words !== ''
                ? $this->firstMessageAnswer->gone($request, FirstMessageRefusal::PlayerGone)
                : throw $gone;
        }
    }

    private function answer(Request $request, string $recipientId, null|string $words): Response
    {
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        $recipient = $this->messageRecipients->ofNewMessage($this->getPlayerProfile->byId($recipientId), $loggedPlayer->playerId);
        $isModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        $loggedPlayerEntity = $this->playerRepository->get($loggedPlayer->playerId);
        $recipientEntity = $this->playerRepository->get($recipientId);

        $existingConversation = $this->conversationRepository->findDirectBetween($loggedPlayerEntity, $recipientEntity);

        // They already talk: the message belongs to that conversation, which has a page of its own. The window goes on
        // to it too (ConversationDetailController answers it with an empty frame)
        if ($existingConversation !== null && $words === null) {
            return $this->redirectToRoute('conversation_detail', ['conversationId' => $existingConversation->id->toString()]);
        }

        $refused = match (true) {
            $words === '' => new RefusedFirstMessage(FirstMessageRefusal::Empty),
            $existingConversation !== null => $this->firstMessageRefusals->in($existingConversation, $loggedPlayerEntity),
            default => $this->firstMessageRefusals->before($loggedPlayerEntity, $recipientEntity, aboutOffer: false),
        };

        if ($words === null || $refused !== null) {
            return $this->firstMessageAnswer->form($request, $recipient, $refused);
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
                ));
        } catch (ConversationNotFound) {
            // Deleted this very moment: sent again, it begins a new one
            return $this->firstMessageAnswer->form($request, $recipient, new RefusedFirstMessage(FirstMessageRefusal::Failed));
        } catch (HandlerFailedException | DbalException $exception) {
            // Bare from the database: refused only when all was written, after the handler (doctrine_transaction)
            return $this->firstMessageAnswer->form($request, $recipient, $this->firstMessageRefusals->after($exception, $loggedPlayerEntity, $recipientEntity));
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
            $existingConversation = $this->conversationRepository->findDirectBetween($loggedPlayerEntity, $recipientEntity);
        }

        return $existingConversation === null
            ? $this->redirectToRoute('conversations_list')
            : $this->redirectToRoute('conversation_detail', ['conversationId' => $existingConversation->id->toString()]);
    }
}
