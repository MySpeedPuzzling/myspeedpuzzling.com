<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\SetUpOnlineVenue;
use SpeedPuzzling\Web\Message\UpdateOnlineVenue;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The organization page links its online venue's lasting address `/play/{slug}` (docs/features/organizer-pages.md
 * "Online check-in on the organisation page", venue.md §3) once the venue is turned on - open or closed alike, the page
 * never tells which - and never shows the passcode, not even to its team.
 */
final class OrganizationOnlineCheckInLinkTest extends WebTestCase
{
    private const string PAGE = '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG;
    private const string SLUG = 'riverbend';
    private const string PASSCODE = 'Tulip 7';

    public function testNoLinkWithoutAVenue(): void
    {
        $browser = self::createClient();
        $browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-org-online-check-in]');
        self::assertStringNotContainsString('/play/', (string) $browser->getResponse()->getContent());
    }

    public function testATurnedOnVenueIsLinkedOpenOrClosedAndItsPasscodeIsNeverShown(): void
    {
        $browser = self::createClient();
        $messageBus = self::getContainer()->get(MessageBusInterface::class);
        $database = self::getContainer()->get(Connection::class);

        // Turned on = closed (SetUpOnlineVenue), with an address and a passcode of the club's own
        $messageBus->dispatch(new SetUpOnlineVenue(Uuid::uuid7()->toString(), OrganizationFixture::ORGANIZATION_RIVERBEND));
        $messageBus->dispatch(new UpdateOnlineVenue(OrganizationFixture::ORGANIZATION_RIVERBEND, self::SLUG, self::PASSCODE));
        $stored = $database->fetchOne('SELECT passcode FROM online_venue WHERE organization_id = :id', ['id' => OrganizationFixture::ORGANIZATION_RIVERBEND]);
        self::assertSame(self::PASSCODE, $stored);

        $this->assertLinkWithoutPasscode($browser, 'closed, as a guest');

        $messageBus->dispatch(new ChangeOnlineVenueOpening(OrganizationFixture::ORGANIZATION_RIVERBEND, true));
        $this->assertLinkWithoutPasscode($browser, 'open, as a guest');

        // Its team (can_manage) gets the same link - the passcode lives on the Online venue page only
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->assertLinkWithoutPasscode($browser, 'open, as its team');
    }

    private function assertLinkWithoutPasscode(KernelBrowser $browser, string $case): void
    {
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful($case);

        $link = $crawler->filter('.ev-org-header [data-org-online-check-in]');
        self::assertCount(1, $link, $case);
        self::assertSame('/play/' . self::SLUG, $link->attr('href'), $case);
        self::assertSame('Online check-in', trim($link->text()), $case);
        self::assertNull($link->attr('target'), $case . ': opens in the app, not outside it');

        $html = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsStringIgnoringCase(self::PASSCODE, $html, $case);
        self::assertStringNotContainsStringIgnoringCase('tulip7', $html, $case);
        self::assertStringNotContainsStringIgnoringCase('Tulip%207', $html, $case);
    }
}
