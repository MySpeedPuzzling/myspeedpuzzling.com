<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetConversations;
use SpeedPuzzling\Web\Results\ConversationOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ConversationStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetConversationsTest extends KernelTestCase
{
    private const string LETTERS_239 = 'ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé ěščřžýáíé';
    private const string LETTERS_240 = self::LETTERS_239 . 'ů';

    private GetConversations $getConversations;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->getConversations = $container->get(GetConversations::class);
    }

    public function testForPlayerReturnsAcceptedConversationsSortedByLastMessageAt(): void
    {
        // PLAYER_REGULAR has CONVERSATION_ACCEPTED (accepted) and CONVERSATION_PENDING (pending, as recipient)
        $conversations = $this->getConversations->forPlayer(PlayerFixture::PLAYER_REGULAR);

        self::assertNotEmpty($conversations);

        // Only accepted conversations should be returned by default
        foreach ($conversations as $conversation) {
            self::assertSame(ConversationStatus::Accepted, $conversation->status);
        }

        // Verify sorted by lastMessageAt DESC
        for ($i = 0; $i < count($conversations) - 1; $i++) {
            if ($conversations[$i]->lastMessageAt !== null && $conversations[$i + 1]->lastMessageAt !== null) {
                self::assertGreaterThanOrEqual(
                    $conversations[$i + 1]->lastMessageAt,
                    $conversations[$i]->lastMessageAt,
                );
            }
        }
    }

    public function testPendingRequestsForPlayerReturnsOnlyPendingWherePlayerIsRecipient(): void
    {
        // PLAYER_REGULAR is recipient of CONVERSATION_PENDING
        $pendingRequests = $this->getConversations->pendingRequestsForPlayer(PlayerFixture::PLAYER_REGULAR);

        self::assertNotEmpty($pendingRequests);

        foreach ($pendingRequests as $request) {
            self::assertSame(ConversationStatus::Pending, $request->status);
        }

        // PLAYER_WITH_STRIPE is initiator of CONVERSATION_PENDING, not recipient
        $pendingForStripe = $this->getConversations->pendingRequestsForPlayer(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertEmpty($pendingForStripe);
    }

    public function testCountUnreadForPlayerReturnsCorrectCount(): void
    {
        // PLAYER_REGULAR has unread MESSAGE_04 from ADMIN in CONVERSATION_ACCEPTED
        $unreadCount = $this->getConversations->countUnreadForPlayer(PlayerFixture::PLAYER_REGULAR);

        self::assertGreaterThanOrEqual(1, $unreadCount);
    }

    public function testCountUnreadForPlayerWithNoUnreadReturnsZero(): void
    {
        // PLAYER_PRIVATE has no conversations
        $unreadCount = $this->getConversations->countUnreadForPlayer(PlayerFixture::PLAYER_PRIVATE);

        self::assertSame(0, $unreadCount);
    }

    /**
     * The Messages count (web header + the apps' top bar) also counts message requests waiting for the player's answer
     * (Jan 2026-12-03) - never one from a player they blocked, never their own outgoing request.
     */
    public function testCountUnreadIncludesIncomingRequests(): void
    {
        // CONVERSATION_PENDING: WITH_STRIPE → REGULAR, waiting for REGULAR's answer
        $withRequest = $this->getConversations->countUnreadForPlayer(PlayerFixture::PLAYER_REGULAR);

        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "UPDATE conversation SET status = 'ignored' WHERE id = :id",
            ['id' => ConversationFixture::CONVERSATION_PENDING],
        );
        self::assertSame($withRequest - 1, $this->getConversations->countUnreadForPlayer(PlayerFixture::PLAYER_REGULAR), 'an answered request no longer counts');

        $connection->executeStatement(
            "UPDATE conversation SET status = 'pending' WHERE id = :id",
            ['id' => ConversationFixture::CONVERSATION_PENDING],
        );
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        self::assertSame($withRequest - 1, $this->getConversations->countUnreadForPlayer(PlayerFixture::PLAYER_REGULAR), 'a blocked player\'s request does not count');
    }

    public function testTheInitiatorsOwnRequestDoesNotCount(): void
    {
        $before = $this->getConversations->countUnreadForPlayer(PlayerFixture::PLAYER_WITH_STRIPE);
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE conversation SET status = 'ignored' WHERE id = :id",
            ['id' => ConversationFixture::CONVERSATION_PENDING],
        );
        self::assertSame($before, $this->getConversations->countUnreadForPlayer(PlayerFixture::PLAYER_WITH_STRIPE));
    }

    public function testForPlayerIncludesMarketplaceConversation(): void
    {
        // PLAYER_WITH_STRIPE has CONVERSATION_MARKETPLACE (accepted)
        $conversations = $this->getConversations->forPlayer(PlayerFixture::PLAYER_WITH_STRIPE);

        $marketplaceConversation = null;
        foreach ($conversations as $conversation) {
            if ($conversation->conversationId === ConversationFixture::CONVERSATION_MARKETPLACE) {
                $marketplaceConversation = $conversation;
                break;
            }
        }

        self::assertNotNull($marketplaceConversation);
        self::assertNotNull($marketplaceConversation->puzzleName);
    }

    /**
     * The row cuts the message to its own width with "…", so the text must be longer than the widest row - and a text
     * that ends before the row does must say so itself.
     */
    #[TestWith(["Hello!\n\nIs the puzzle\tstill  free? ", 'Hello! Is the puzzle still free?'], 'line breaks are spaces')]
    #[TestWith([self::LETTERS_240, self::LETTERS_240], 'the longest one that stays whole')]
    #[TestWith([self::LETTERS_240 . 'é', self::LETTERS_239 . '…'], 'one letter more')]
    #[TestWith([self::LETTERS_240 . "\n" . self::LETTERS_240, self::LETTERS_239 . '…'], 'a long one')]
    public function testTheLastMessageIsOneLineAndNeverJustStops(string $message, string $preview): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            'UPDATE chat_message SET content = :content WHERE conversation_id IN (:accepted, :pending)',
            ['content' => $message, 'accepted' => ConversationFixture::CONVERSATION_ACCEPTED, 'pending' => ConversationFixture::CONVERSATION_PENDING],
        );
        $connection->executeStatement(
            "UPDATE conversation SET status = 'ignored' WHERE id = :id",
            ['id' => ConversationFixture::CONVERSATION_PENDING],
        );

        self::assertSame($preview, $this->previewOf(ConversationFixture::CONVERSATION_ACCEPTED, $this->getConversations->forPlayer(PlayerFixture::PLAYER_REGULAR)));
        self::assertSame($preview, $this->previewOf(ConversationFixture::CONVERSATION_PENDING, $this->getConversations->ignoredForPlayer(PlayerFixture::PLAYER_REGULAR)));
    }

    /**
     * @param array<ConversationOverview> $conversations
     */
    private function previewOf(string $conversationId, array $conversations): null|string
    {
        foreach ($conversations as $conversation) {
            if ($conversation->conversationId === $conversationId) {
                return $conversation->lastMessagePreview;
            }
        }

        self::fail('The conversation is not in the list.');
    }
}
