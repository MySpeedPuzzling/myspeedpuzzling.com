<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Messaging;

use SpeedPuzzling\Web\Exceptions\ConversationNotFound;
use SpeedPuzzling\Web\Exceptions\ConversationRequestAlreadyPending;
use SpeedPuzzling\Web\Exceptions\DirectMessagesDisabled;
use SpeedPuzzling\Web\Message\MarkMessagesAsRead;
use SpeedPuzzling\Web\Message\SendMessage;
use SpeedPuzzling\Web\Message\StartConversation;
use SpeedPuzzling\Web\Query\GetMessages;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\MercureTopicCollector;
use SpeedPuzzling\Web\Services\MessageRecipients;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ConversationStatus;
use SpeedPuzzling\Web\Value\PrefetchRequest;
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
        readonly private TranslatorInterface $translator,
        readonly private ConversationRepository $conversationRepository,
        readonly private PlayerRepository $playerRepository,
        readonly private GetMessages $getMessages,
        readonly private MercureTopicCollector $mercureTopicCollector,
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
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        $recipient = $this->messageRecipients->ofNewMessage($this->getPlayerProfile->byId($recipientId), $loggedPlayer->playerId);
        $isModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        $loggedPlayerEntity = $this->playerRepository->get($loggedPlayer->playerId);
        $recipientEntity = $this->playerRepository->get($recipientId);

        $existingConversation = $this->conversationRepository->findDirectBetween($loggedPlayerEntity, $recipientEntity);

        if ($existingConversation !== null) {
            $isRecipient = $existingConversation->recipient?->id->toString() === $loggedPlayer->playerId;

            // Handle sending message to existing conversation
            if ($request->isMethod('POST')) {
                $messageContent = trim($request->request->getString('message'));

                if ($messageContent !== '') {
                    try {
                        $this->messageBus->dispatch(new SendMessage(
                            conversationId: $existingConversation->id->toString(),
                            senderId: $loggedPlayer->playerId,
                            content: $messageContent,
                        ));
                    } catch (ConversationNotFound) {
                        // Deleted between loading this page and sending.
                        $this->addFlash('warning', $this->translator->trans('messaging.conversation_unavailable'));

                        return $this->redirectToRoute('conversations_list');
                    }
                }

                // The page goes on to the conversation; drawn again here, Turbo would throw it away
                if (!$isModal) {
                    return $this->redirectToRoute('conversation_detail', ['conversationId' => $existingConversation->id->toString()]);
                }
            }

            $messages = $this->getMessages->forConversation($existingConversation->id->toString(), $loggedPlayer->playerId)->messages;

            // Not on a prefetch: nobody has opened the conversation yet
            if ($existingConversation->status === ConversationStatus::Accepted && !PrefetchRequest::is($request)) {
                $this->messageBus->dispatch(new MarkMessagesAsRead(
                    conversationId: $existingConversation->id->toString(),
                    playerId: $loggedPlayer->playerId,
                ));
            }

            $conversationIdStr = $existingConversation->id->toString();
            $this->mercureTopicCollector->addTopic('/messages/' . $conversationIdStr . '/user/' . $loggedPlayer->playerId);
            $this->mercureTopicCollector->addTopic('/conversation/' . $conversationIdStr . '/read/' . $loggedPlayer->playerId);
            $this->mercureTopicCollector->addTopic('/conversation/' . $conversationIdStr . '/typing');

            return $this->render(
                $isModal ? 'messaging/start_conversation_modal.html.twig' : 'messaging/start_conversation.html.twig',
                [
                    'recipient' => $recipient,
                    'conversation' => $existingConversation,
                    'messages' => $messages,
                    'is_recipient' => $isRecipient,
                ],
            );
        }

        $templateParams = [
            'recipient' => $recipient,
        ];

        if ($request->isMethod('POST')) {
            $messageContent = trim($request->request->getString('message'));
            $refused = new Response(status: $isModal ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);

            if ($messageContent === '') {
                $this->addFlash('danger', $this->translator->trans('messaging.message_empty'));

                return $this->render(
                    $isModal ? 'messaging/start_conversation_modal.html.twig' : 'messaging/start_conversation.html.twig',
                    $templateParams,
                    $refused,
                );
            }

            try {
                $this->messageBus->dispatch(new StartConversation(
                    initiatorId: $loggedPlayer->playerId,
                    recipientId: $recipientId,
                    initialMessage: $messageContent,
                ));

                // From the window only: the full page answered with a stream stays on its form (.claude/rules/frontend.md)
                if ($isModal && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                    $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                    return $this->render('messaging/_start_conversation_stream.html.twig', [
                        'message' => $this->translator->trans('messaging.request_sent'),
                    ]);
                }

                $this->addFlash('success', $this->translator->trans('messaging.request_sent'));
                $conversation = $this->conversationRepository->findDirectBetween($loggedPlayerEntity, $recipientEntity);

                return $conversation === null
                    ? $this->redirectToRoute('conversations_list')
                    : $this->redirectToRoute('conversation_detail', ['conversationId' => $conversation->id->toString()]);
            } catch (HandlerFailedException $exception) {
                $realException = $exception->getPrevious();

                if ($realException instanceof DirectMessagesDisabled) {
                    $this->addFlash('warning', $this->translator->trans('messaging.direct_messages_disabled'));
                } elseif ($realException instanceof ConversationRequestAlreadyPending) {
                    $this->addFlash('warning', $this->translator->trans('messaging.pending_request_exists'));

                    return $this->redirectToRoute('conversations_list');
                } else {
                    $this->addFlash('danger', $this->translator->trans('messaging.send_failed'));
                }

                return $this->render(
                    $isModal ? 'messaging/start_conversation_modal.html.twig' : 'messaging/start_conversation.html.twig',
                    $templateParams,
                    $refused,
                );
            }
        }

        return $this->render(
            $isModal ? 'messaging/start_conversation_modal.html.twig' : 'messaging/start_conversation.html.twig',
            $templateParams,
        );
    }
}
