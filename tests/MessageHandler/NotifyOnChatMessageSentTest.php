<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Events\ChatMessageSent;
use SpeedPuzzling\Web\MessageHandler\NotifyOnChatMessageSent;
use SpeedPuzzling\Web\Query\GetConversations;
use SpeedPuzzling\Web\Tests\DataFixtures\ChatMessageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mercure\Update;

/**
 * The live Messages count (web header + the apps' top bar, docs/features/mobile-apps/native-chrome.md "Top bar"): a new
 * message request reaches its recipient's badge at once, like an unread message of an accepted conversation.
 */
final class NotifyOnChatMessageSentTest extends KernelTestCase
{
    public function testANewRequestUpdatesTheRecipientsMessagesCount(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $hub = $container->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);
        $hub->reset();

        // MESSAGE_PENDING: WITH_STRIPE's request to REGULAR (CONVERSATION_PENDING)
        $container->get(NotifyOnChatMessageSent::class)(new ChatMessageSent(
            chatMessageId: Uuid::fromString(ChatMessageFixture::MESSAGE_PENDING),
            conversationId: Uuid::fromString(ConversationFixture::CONVERSATION_PENDING),
            senderId: PlayerFixture::PLAYER_WITH_STRIPE,
        ));

        $updates = array_values(array_filter(
            $hub->getPublishedUpdates(),
            static fn (Update $update): bool => $update->getTopics() === ['/unread-count/' . PlayerFixture::PLAYER_REGULAR],
        ));
        self::assertCount(1, $updates, 'the recipient\'s count is published');

        $count = $container->get(GetConversations::class)->countUnreadForPlayer(PlayerFixture::PLAYER_REGULAR);
        self::assertStringContainsString('id="native-nav-badge-messages" value="' . $count . '"', $updates[0]->getData());

        foreach ($hub->getPublishedUpdates() as $update) {
            self::assertNotSame(['/unread-count/' . PlayerFixture::PLAYER_WITH_STRIPE], $update->getTopics(), 'the sender\'s own request is no count of theirs');
        }
    }
}
