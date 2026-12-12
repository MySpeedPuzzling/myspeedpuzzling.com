<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\NotificationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A tap on a push opens its page with `?pushed=<sent_push id>`; the request records the open once, for the push's own
 * player only, and the page answers as without the marker (docs/features/mobile-apps/push-notifications.md "Opens").
 */
final class PushOpenedTest extends WebTestCase
{
    private function openedAt(string $sentPushId): mixed
    {
        return self::getContainer()->get(Connection::class)
            ->fetchOne('SELECT opened_at FROM sent_push WHERE id = :id', ['id' => $sentPushId]);
    }

    public function testThePushesOwnPlayerOpeningItsPageRecordsTheOpenOnce(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertNull($this->openedAt(NotificationFixture::SENT_PUSH_CHAT));

        $browser->request('GET', '/en/notifications?pushed=' . NotificationFixture::SENT_PUSH_CHAT);
        self::assertResponseIsSuccessful();

        $firstOpen = $this->openedAt(NotificationFixture::SENT_PUSH_CHAT);
        self::assertIsString($firstOpen);

        // The marker never reaches the links the page builds from the query (the language switcher). A return URL may
        // keep it (a form's hidden `return`): opening it again records nothing new
        $hrefs = $browser->getCrawler()->filter('a[href]')->each(static fn ($link): string => (string) $link->attr('href'));
        self::assertNotEmpty($hrefs);

        foreach ($hrefs as $href) {
            self::assertStringNotContainsString('pushed=', $href);
        }

        // A reload (or Back, or a return link) carries the marker again: the first open stays
        $browser->request('GET', '/en/notifications?pushed=' . NotificationFixture::SENT_PUSH_CHAT);
        self::assertResponseIsSuccessful();
        self::assertSame($firstOpen, $this->openedAt(NotificationFixture::SENT_PUSH_CHAT));
    }

    public function testSomebodyElseOrAGuestOpeningTheLinkRecordsNothing(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/puzzle?pushed=' . NotificationFixture::SENT_PUSH_CHAT);
        self::assertResponseIsSuccessful();
        self::assertNull($this->openedAt(NotificationFixture::SENT_PUSH_CHAT));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/notifications?pushed=' . NotificationFixture::SENT_PUSH_CHAT);
        self::assertResponseIsSuccessful();
        self::assertNull($this->openedAt(NotificationFixture::SENT_PUSH_CHAT));
    }

    public function testAnUnknownOrMalformedMarkerStillOpensThePage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $browser->request('GET', '/en/notifications?pushed=not-a-uuid');
        self::assertResponseIsSuccessful();

        $browser->request('GET', '/en/notifications?pushed=018d0009-0000-0000-0000-0000000000ff');
        self::assertResponseIsSuccessful();

        $browser->request('GET', '/en/notifications?pushed[]=x');
        self::assertResponseIsSuccessful();
        self::assertNull($this->openedAt(NotificationFixture::SENT_PUSH_CHAT));
    }
}
