<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Messaging;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class StartMarketplaceConversationControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/messages/new/offer/' . SellSwapListItemFixture::SELLSWAP_01);

        $this->assertResponseRedirects();
    }

    public function testPageLoadsWithListingContext(): void
    {
        $browser = self::createClient();

        // PLAYER_REGULAR is not the owner of SELLSWAP_01 (owned by PLAYER_WITH_STRIPE)
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/messages/new/offer/' . SellSwapListItemFixture::SELLSWAP_01);

        $this->assertResponseIsSuccessful();
    }

    /**
     * It leads to a conversation that already exists: opening it marks its messages read, a prefetch or an app's HTTP
     * client repeating an interrupted load does not
     */
    public function testOnlyOpeningThePageMarksTheMessagesRead(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->executeStatement(
            'UPDATE chat_message SET read_at = NULL WHERE conversation_id = :conversation AND sender_id <> :reader',
            ['conversation' => ConversationFixture::CONVERSATION_MARKETPLACE, 'reader' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        $unread = static function () use ($connection): int {
            /** @var int|string $count */
            $count = $connection->fetchOne(
                'SELECT COUNT(*) FROM chat_message WHERE conversation_id = :conversation AND sender_id <> :reader AND read_at IS NULL',
                ['conversation' => ConversationFixture::CONVERSATION_MARKETPLACE, 'reader' => PlayerFixture::PLAYER_WITH_FAVORITES],
            );

            return (int) $count;
        };
        $before = $unread();
        self::assertGreaterThan(0, $before, 'The conversation needs a message to the reader');

        // The redirect keeps the headers, like a browser's own
        $browser->followRedirects();

        foreach (['HTTP_SEC_PURPOSE' => 'prefetch', 'HTTP_USER_AGENT' => 'okhttp/5.3.2'] as $header => $value) {
            $browser->request('GET', '/en/messages/new/offer/' . SellSwapListItemFixture::SELLSWAP_01, server: [$header => $value]);
            $this->assertResponseIsSuccessful();
            self::assertSame($before, $unread(), $header);
        }

        $browser->request('GET', '/en/messages/new/offer/' . SellSwapListItemFixture::SELLSWAP_01);
        self::assertSame(0, $unread());
    }

    public function testCannotContactYourself(): void
    {
        $browser = self::createClient();

        // PLAYER_WITH_STRIPE is the owner of SELLSWAP_01
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/messages/new/offer/' . SellSwapListItemFixture::SELLSWAP_01);

        $this->assertResponseRedirects('/en/messages');
    }

    public function testSubmittingCreatesConversation(): void
    {
        $browser = self::createClient();

        // PLAYER_ADMIN is not the owner of SELLSWAP_01
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/messages/new/offer/' . SellSwapListItemFixture::SELLSWAP_01);
        $this->assertResponseIsSuccessful();

        $browser->submitForm('Send message', [
            'message' => 'Hi, I am interested in your puzzle!',
        ]);

        $conversation = $browser->getContainer()->get(Connection::class)->fetchOne(
            'SELECT id FROM conversation WHERE initiator_id = :player AND sell_swap_list_item_id = :listing',
            ['player' => PlayerFixture::PLAYER_ADMIN, 'listing' => SellSwapListItemFixture::SELLSWAP_01],
        );
        self::assertIsString($conversation);
        $this->assertResponseRedirects('/en/messages/' . $conversation);
    }
}
