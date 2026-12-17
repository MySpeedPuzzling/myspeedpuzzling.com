<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineVenue;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The online venue's pages for organisers and hosts (docs/features/online-competitions/venue.md §3): turning it on,
 * opening it and changing its address and passcode (the organisation's team only), the attendance view and its answers
 * (the event's organisers only) - and who may not.
 */
final class OnlineVenueHostPagesTest extends WebTestCase
{
    private KernelBrowser $browser;
    private Connection $database;
    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        $this->browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);
        $this->database = self::getContainer()->get(Connection::class);
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
    }

    public function testTheTeamTurnsTheVenueOnOpensItAndChangesItsAddress(): void
    {
        $settings = '/en/organization-online-venue/' . OrganizationFixture::ORGANIZATION_RIVERBEND;

        // Somebody outside the team, and a guest
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', $settings);
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $this->browser->request('GET', $settings);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-venue-off]'));
        self::assertNull(self::getContainer()->get(OnlineVenueRepository::class)->findOfOrganization(OrganizationFixture::ORGANIZATION_RIVERBEND));

        // The organisation's edit page links it
        $crawler = $this->browser->request('GET', '/en/edit-organization/' . OrganizationFixture::ORGANIZATION_RIVERBEND);
        self::assertSame($settings, $crawler->filter('[data-online-venue-card] a')->attr('href'));

        $this->browser->request('POST', $settings, ['_token' => 'csrf-token', 'action' => 'setup']);
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-venue-closed]'));
        self::assertStringContainsString('/play/riverbend-jigsaw-ass', $crawler->filter('[data-venue-address]')->text());
        self::assertSame(6, strlen($crawler->filter('[data-venue-passcode]')->text()));
        self::assertCount(1, $crawler->filter('.online-join-link-qr svg'));

        $this->browser->request('POST', $settings, ['_token' => 'csrf-token', 'action' => 'open']);
        $crawler = $this->browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-venue-open]'));

        // A wrong address shows the form again
        $this->browser->request('POST', $settings, ['_token' => 'csrf-token', 'action' => 'save', 'slug' => '-x', 'passcode' => 'Maple Leaf']);
        self::assertResponseStatusCodeSame(422);

        $this->browser->request('POST', $settings, ['_token' => 'csrf-token', 'action' => 'save', 'slug' => 'Riverbend', 'passcode' => 'Maple Leaf']);
        self::assertResponseStatusCodeSame(303);
        $venue = self::getContainer()->get(OnlineVenueRepository::class)->findOfOrganization(OrganizationFixture::ORGANIZATION_RIVERBEND);
        self::assertNotNull($venue);
        self::assertSame('riverbend', $venue->slug);
        self::assertSame('Maple Leaf', $venue->passcode);
    }

    public function testOrganisersAnswerCheckInsAndNobodyElseMay(): void
    {
        $venueId = OnlineVenueScene::build($this->database, $this->messageBus);
        $requestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new CheckInToVenue($requestId, $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Olivia Online <b>', null, OnlineToken::generate()));
        $this->messageBus->dispatch(new CheckInToVenue(Uuid::uuid7()->toString(), $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Arthur Anonymous', null, OnlineToken::generate()));

        $attendance = '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance';
        $answer = $attendance . '/' . $requestId;

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', $attendance);
        self::assertResponseStatusCodeSame(403);
        $this->browser->request('POST', $answer, ['_token' => 'csrf-token', 'decision' => 'yes', 'participant' => 'new']);
        self::assertResponseStatusCodeSame(403);
        $this->browser->request('POST', $attendance . '/take-back/' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, ['_token' => 'csrf-token']);
        self::assertResponseStatusCodeSame(403);

        // The organisation's maintainer hosts its events
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $this->browser->request('GET', $attendance);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-venue-waiting="' . $requestId . '"]'));
        self::assertStringContainsString('Olivia Online <b>', $crawler->filter('[data-venue-waiting="' . $requestId . '"]')->text());
        // A guest's request never gets the account holder's row
        self::assertNotNull($crawler->filter('[data-venue-let-in-as="' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '"]')->attr('disabled'));
        self::assertCount(1, $crawler->filter('[data-venue-group="arrived"] [data-venue-person="' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS . '"]'));
        self::assertCount(1, $crawler->filter('[data-venue-group="missing"] [data-venue-person="' . OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN . '"]'));

        // The list part alone, for the live refresh
        $this->browser->request('GET', $attendance . '?part=list');
        self::assertStringNotContainsString('<html', (string) $this->browser->getResponse()->getContent());

        $this->browser->request('POST', $answer, ['_token' => 'csrf-token', 'decision' => 'yes', 'participant' => 'new']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('accepted', $this->database->fetchOne('SELECT status FROM online_check_in_request WHERE id = :id', ['id' => $requestId]));

        $this->browser->request('POST', $attendance . '/take-back/' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, ['_token' => 'csrf-token']);
        self::assertResponseStatusCodeSame(303);
        self::assertNull($this->database->fetchOne('SELECT checked_in_at FROM competition_participant WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]));

        // The Online timing page links the check-ins
        $crawler = $this->browser->request('GET', '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/links');
        self::assertSame($attendance, $crawler->filter('[data-online-venue-link] a')->attr('href'));
    }
}
