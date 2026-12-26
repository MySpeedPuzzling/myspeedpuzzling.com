<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Messaging;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ConversationsListControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/messages');

        $this->assertResponseRedirects();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/messages');

        $this->assertResponseIsSuccessful();
    }

    public function testPageShowsConversationsForUser(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/messages');

        $this->assertResponseIsSuccessful();
    }

    public function testPageStaysInTheVisitorsLanguage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/cs/messages');

        $this->assertResponseIsSuccessful();
        self::assertSame('cs', $crawler->filter('html')->attr('lang'));
        self::assertGreaterThan(0, $crawler->filter('a[href^="/cs/messages/"]')->count());
    }

    public function testARequestAsksForTheSamePriceAsItsConversationAndNamesThePuzzleOnce(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $id = ConversationFixture::CONVERSATION_MARKETPLACE;
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $price = $browser->request('GET', '/en/messages/' . $id)->filter('.conversation-puzzle-offer strong')->text();
        // A price never breaks between its number and its currency: a no-break space
        self::assertMatchesRegularExpression('/^\d+\x{00A0}\S+$/u', $price);

        foreach (['pending' => ['requests', '#request-'], 'ignored' => ['ignored', '#ignored-']] as $status => [$tab, $place]) {
            $database->executeStatement('UPDATE conversation SET status = :status WHERE id = :id', ['status' => $status, 'id' => $id]);
            $card = $browser->request('GET', '/en/messages?tab=' . $tab)->filter($place . $id);
            self::assertSame($price, $card->filter('.conversation-puzzle-offer strong')->text(), $status);
            self::assertSame(1, substr_count($card->text(), $card->filter('.puzzle-row-name')->text()), $status);
        }
    }

    public function testAPartnerWithoutANameIsListedByTheirCode(): void
    {
        $browser = self::createClient();
        // PLAYER_ADMIN (code "admin") is PLAYER_REGULAR's partner in CONVERSATION_ACCEPTED
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET name = NULL WHERE id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/messages');

        $this->assertResponseIsSuccessful();
        $names = $crawler->filter('.list-group-item .fw-bold')->each(static fn ($node): string => mb_trim($node->text()));
        self::assertContains('#ADMIN', $names);
        self::assertNotContains('admin', $names);
    }
}
