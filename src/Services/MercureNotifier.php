<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\Messaging\OffersInChats;
use SpeedPuzzling\Web\Value\BellCount;
use SpeedPuzzling\Web\Entity\ChatMessage;
use SpeedPuzzling\Web\Entity\Conversation;
use SpeedPuzzling\Web\Results\ChatPuzzle;
use SpeedPuzzling\Web\Results\MessageView;
use SpeedPuzzling\Web\Services\Listmonk\ListmonkNewsletterLists;
use SpeedPuzzling\Web\Value\ChatOffer;
use SpeedPuzzling\Web\Value\SystemMessageType;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;

final class MercureNotifier implements ResetInterface
{
    public function __construct(
        private readonly HubInterface $hub,
        private readonly Environment $twig,
        private readonly LoggerInterface $logger,
        private readonly LocaleSwitcher $localeSwitcher,
        private readonly ClockInterface $clock,
        private readonly OffersInChats $offersInChats,
    ) {
    }

    public function notifyNewConversationRequest(Conversation $conversation): void
    {
        if ($conversation->recipient === null || $conversation->initiator === null) {
            return;
        }

        $this->publish(new Update(
            '/conversations/' . $conversation->recipient->id->toString(),
            json_encode([
                'type' => 'new_request',
                'conversationId' => $conversation->id->toString(),
                'initiatorId' => $conversation->initiator->id->toString(),
            ], JSON_THROW_ON_ERROR),
            private: true,
        ));
    }

    public function notifyConversationAccepted(Conversation $conversation): void
    {
        if ($conversation->initiator === null) {
            return;
        }

        $this->publish(new Update(
            '/conversations/' . $conversation->initiator->id->toString(),
            json_encode([
                'type' => 'accepted',
                'conversationId' => $conversation->id->toString(),
            ], JSON_THROW_ON_ERROR),
            private: true,
        ));
    }

    public function notifyConversationIgnored(Conversation $conversation): void
    {
        if ($conversation->initiator === null) {
            return;
        }

        $this->publish(new Update(
            '/conversations/' . $conversation->initiator->id->toString(),
            json_encode([
                'type' => 'ignored',
                'conversationId' => $conversation->id->toString(),
            ], JSON_THROW_ON_ERROR),
            private: true,
        ));
    }

    public function notifyNewMessage(ChatMessage $chatMessage): void
    {
        assert($chatMessage->sender !== null);
        $senderId = $chatMessage->sender->id->toString();
        $conversation = $chatMessage->conversation;

        if ($conversation->initiator === null || $conversation->recipient === null) {
            return;
        }

        $reader = $conversation->initiator->id->toString() === $senderId ? $conversation->recipient : $conversation->initiator;

        $messageView = new MessageView(
            messageId: $chatMessage->id->toString(),
            senderId: $senderId,
            senderName: $chatMessage->sender->name,
            senderAvatar: $chatMessage->sender->avatar,
            content: $chatMessage->content,
            sentAt: $chatMessage->sentAt,
            readAt: null,
            isOwnMessage: false,
            senderCode: $chatMessage->sender->code,
            senderCountry: $chatMessage->sender->country,
        );

        $html = $this->twig->render('messaging/_new_message_stream.html.twig', [
            'message' => $messageView,
            // Rendered on a worker, where nobody is signed in: the clock is the one of who gets it
            'reader_zone' => ReadersClock::of($reader->timezone, $reader->country),
        ]);

        $this->publish(new Update(
            '/messages/' . $conversation->id->toString() . '/user/' . $reader->id->toString(),
            $html,
            private: true,
        ));
    }

    /**
     * @return bool false = the hub did not take it
     */
    public function notifySystemMessage(ChatMessage $chatMessage): bool
    {
        assert($chatMessage->systemMessageType !== null);

        $conversation = $chatMessage->conversation;

        if ($conversation->initiator === null || $conversation->recipient === null) {
            return true;
        }

        $initiator = $conversation->initiator;
        $recipient = $conversation->recipient;
        $targetPlayerId = $chatMessage->systemMessageTargetPlayerId?->toString();
        $now = $this->clock->now();
        // A listing that is sold or removed leaves right after this: no price, as on the page from then on
        $leaving = in_array($chatMessage->systemMessageType, [SystemMessageType::ListingSold, SystemMessageType::ListingRemoved], true);
        $box = $conversation->boxName === null ? null : $this->offersInChats->inLine(new ChatOffer(
            $conversation->sellSwapListItem?->id->toString(),
            $conversation->puzzle?->id->toString(),
            $conversation->boxName,
        ));
        $puzzle = $conversation->boxName !== null && $box === null
            ? null
            : ChatPuzzle::fromPuzzle($conversation->puzzle, $leaving ? null : $conversation->sellSwapListItem, $now, $box);
        $puzzleId = $conversation->boxName === null && $conversation->puzzle?->isHiddenAt($now) === false ? $conversation->puzzle->id->toString() : null;

        foreach ([[$initiator, $recipient], [$recipient, $initiator]] as [$viewer, $otherParticipant]) {
            $viewerId = $viewer->id->toString();
            $otherParticipantId = $otherParticipant->id->toString();
            $translationKey = SystemMessageType::resolveTranslationKey(
                $chatMessage->systemMessageType,
                $targetPlayerId,
                $viewerId,
                $otherParticipantId,
                ofBox: $conversation->boxName !== null,
            );

            $messageView = new MessageView(
                messageId: $chatMessage->id->toString(),
                senderId: null,
                senderName: null,
                senderAvatar: null,
                content: '',
                sentAt: $chatMessage->sentAt,
                readAt: null,
                isOwnMessage: false,
                isSystemMessage: true,
                systemTranslationKey: $translationKey,
                puzzleId: $puzzleId,
                puzzle: $puzzle,
            );

            // One player's action tells both: the words, the links and the day are of the one who reads them
            $html = $this->localeSwitcher->runWithLocale(
                ListmonkNewsletterLists::normalizeLocale($viewer->locale),
                fn (): string => $this->twig->render('messaging/_new_message_stream.html.twig', [
                    'message' => $messageView,
                    'reader_zone' => ReadersClock::of($viewer->timezone, $viewer->country),
                ]),
            );

            if (
                $this->publish(new Update(
                    '/messages/' . $conversation->id->toString() . '/user/' . $viewerId,
                    $html,
                    private: true,
                )) === false
            ) {
                return false;
            }
        }

        return true;
    }

    public function notifyMessagesRead(string $conversationId, string $senderId): void
    {
        $this->publish(new Update(
            '/conversation/' . $conversationId . '/read/' . $senderId,
            json_encode([
                'type' => 'read',
            ], JSON_THROW_ON_ERROR),
            private: true,
        ));
    }

    public function notifyConversationListChanged(string $playerId): bool
    {
        return $this->publish(new Update(
            '/conversations/' . $playerId,
            json_encode([
                'type' => 'list_changed',
            ], JSON_THROW_ON_ERROR),
            private: true,
        ));
    }

    public function notifyUnreadCountChanged(string $playerId, int $count): bool
    {
        $html = $this->twig->render('messaging/_unread_badge_stream.html.twig', [
            'count' => $count,
        ]);

        return $this->publish(new Update(
            '/unread-count/' . $playerId,
            $html,
            private: true,
        ));
    }

    /**
     * The live bell (docs/features/notifications.md "Live badge"): what the reader's bell shows, on their own private
     * topic. Only numbers - rendered in somebody else's request or on a worker, so nothing translated nor personal.
     *
     * @return bool false = the hub did not take it (logged)
     */
    public function notifyNotificationsCountChanged(string $playerId, BellCount $bell): bool
    {
        $html = $this->twig->render('notifications/_unread_count_stream.html.twig', [
            'bell' => $bell,
        ]);

        return $this->publish(new Update(
            self::notificationsCountTopic($playerId),
            $html,
            private: true,
        ));
    }

    public static function notificationsCountTopic(string $playerId): string
    {
        return '/notifications-count/' . strtolower($playerId);
    }

    /**
     * Fail-open: live updates are a convenience - a hub that is down or restarting must never fail the request or
     * roll back the handler that changed the data (e.g. a system message sent from a marketplace handler).
     */
    private function publish(Update $update): bool
    {
        try {
            $this->hub->publish($update);

            return true;
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not publish a Mercure update', [
                'topics' => $update->getTopics(),
                'exception' => $exception,
            ]);

            return false;
        }
    }

    public function reset(): void
    {
        // No cached state to reset
    }
}
