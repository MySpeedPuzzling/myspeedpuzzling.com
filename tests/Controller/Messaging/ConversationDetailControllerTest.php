<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Messaging;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ConversationDetailControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_ACCEPTED);

        $this->assertResponseRedirects();
    }

    public function testParticipantCanView(): void
    {
        $browser = self::createClient();

        // PLAYER_REGULAR is initiator of CONVERSATION_ACCEPTED
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_ACCEPTED);

        $this->assertResponseIsSuccessful();
    }

    public function testAConversationWithoutAMessageInvitesToWriteTheFirstOne(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'DELETE FROM chat_message WHERE conversation_id = :conversation',
            ['conversation' => ConversationFixture::CONVERSATION_ACCEPTED],
        );

        foreach (['/en/messages/' . ConversationFixture::CONVERSATION_ACCEPTED, '/en/messages/new/' . PlayerFixture::PLAYER_ADMIN] as $page) {
            $messages = $browser->request('GET', $page)->filter('#messages-container');

            // Last in its list: the first message is added under it, _status-line.scss hides the line then
            self::assertSame('No messages yet. Write the first one.', $messages->children()->last()->text(), $page);
            self::assertStringContainsString('chat-empty', (string) $messages->children()->last()->attr('class'), $page);
            self::assertCount(1, $browser->getCrawler()->filter('textarea[name="message"]'), $page);
        }
    }

    /**
     * A prefetch (Sec-Purpose / X-Sec-Purpose / Purpose: prefetch) or an app's HTTP client repeating an interrupted load
     * shows the conversation without marking its messages read - only opening it does
     */
    public function testAPrefetchMarksNoMessageRead(): void
    {
        $browser = self::createClient();
        // PLAYER_ADMIN is the recipient of CONVERSATION_ACCEPTED
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->executeStatement(
            'UPDATE chat_message SET read_at = NULL WHERE conversation_id = :conversation AND sender_id <> :reader',
            ['conversation' => ConversationFixture::CONVERSATION_ACCEPTED, 'reader' => PlayerFixture::PLAYER_ADMIN],
        );
        $unread = $this->unreadFor($connection, PlayerFixture::PLAYER_ADMIN);
        self::assertGreaterThan(0, $unread, 'The conversation needs a message to the reader');

        foreach (['HTTP_SEC_PURPOSE' => 'prefetch;prerender', 'HTTP_X_SEC_PURPOSE' => 'prefetch', 'HTTP_PURPOSE' => 'prefetch', 'HTTP_X_PURPOSE' => 'preview', 'HTTP_USER_AGENT' => 'okhttp/5.3.2'] as $header => $value) {
            // "Write a message" to a player one already talks to shows the same conversation
            foreach (['/en/messages/' . ConversationFixture::CONVERSATION_ACCEPTED, '/en/messages/new/' . PlayerFixture::PLAYER_REGULAR] as $page) {
                $browser->request('GET', $page, server: [$header => $value]);
                $this->assertResponseIsSuccessful();
                self::assertSame($unread, $this->unreadFor($connection, PlayerFixture::PLAYER_ADMIN), $page . ' ' . $header);
            }
        }

        // A visit does, on either page
        foreach (['/en/messages/' . ConversationFixture::CONVERSATION_ACCEPTED, '/en/messages/new/' . PlayerFixture::PLAYER_REGULAR] as $page) {
            $connection->executeStatement(
                'UPDATE chat_message SET read_at = NULL WHERE conversation_id = :conversation AND sender_id <> :reader',
                ['conversation' => ConversationFixture::CONVERSATION_ACCEPTED, 'reader' => PlayerFixture::PLAYER_ADMIN],
            );
            $browser->request('GET', $page);
            $this->assertResponseIsSuccessful();
            self::assertSame(0, $this->unreadFor($connection, PlayerFixture::PLAYER_ADMIN), $page);
        }
    }

    private function unreadFor(Connection $connection, string $readerId): int
    {
        /** @var int|string $count */
        $count = $connection->fetchOne(
            'SELECT COUNT(*) FROM chat_message WHERE conversation_id = :conversation AND sender_id <> :reader AND read_at IS NULL',
            ['conversation' => ConversationFixture::CONVERSATION_ACCEPTED, 'reader' => $readerId],
        );

        return (int) $count;
    }

    public function testRecipientCanView(): void
    {
        $browser = self::createClient();

        // PLAYER_ADMIN is recipient of CONVERSATION_ACCEPTED
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_ACCEPTED);

        $this->assertResponseIsSuccessful();
    }

    public function testAPuzzleKeptSecretIsNamedWithoutItsPictureOrALink(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $url = '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE;

        $card = $browser->request('GET', $url)->filter('.conversation-puzzle');
        $name = $card->filter('a.puzzle-row-name')->text();
        $puzzleId = basename((string) $card->filter('a.puzzle-row-name')->attr('href'));
        self::assertCount(1, $card->filter('img'));

        self::getContainer()->get(Connection::class)->executeStatement("UPDATE puzzle SET image = 'secret-box.jpg', hide_image_until = '2099-01-01' WHERE id = :id", ['id' => $puzzleId]);
        // The kept kernel would answer with the puzzle it has loaded already
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $page = $browser->request('GET', $url);
        $card = $page->filter('.conversation-puzzle');

        self::assertSame($name, $card->filter('.puzzle-row-name')->text());
        self::assertCount(1, $card->filter('.puzzle-row-secret'));
        self::assertCount(0, $card->filter('a, img'));
        self::assertStringNotContainsString($puzzleId, $card->outerHtml());
        self::assertStringNotContainsString('secret-box', $page->outerHtml());
    }

    public function testNonParticipantGets403(): void
    {
        $browser = self::createClient();

        // PLAYER_PRIVATE is not a participant of CONVERSATION_ACCEPTED
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_ACCEPTED);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testPendingConversationVisibleToParticipants(): void
    {
        $browser = self::createClient();

        // PLAYER_REGULAR is recipient of CONVERSATION_PENDING
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_PENDING);

        $this->assertResponseIsSuccessful();
    }

    public function testConversationDetailShowsRateButtonForCompletedTransaction(): void
    {
        $browser = self::createClient();

        // WITH_FAVORITES is initiator of CONVERSATION_MARKETPLACE_COMPLETED
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE_COMPLETED);

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a.btn-outline-primary:contains("Rate transaction")'));
    }

    public function testAPartnerWithoutANameIsNamedByTheirCode(): void
    {
        $browser = self::createClient();
        // PLAYER_ADMIN (code "admin") is the recipient of CONVERSATION_ACCEPTED - without a name they are "#ADMIN"
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET name = NULL WHERE id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_ACCEPTED);

        $this->assertResponseIsSuccessful();
        self::assertSame('#ADMIN', trim($crawler->filter('.conversation-header h1')->text()));
        self::assertStringContainsString('#ADMIN', $crawler->filter('title')->text());
    }
}
