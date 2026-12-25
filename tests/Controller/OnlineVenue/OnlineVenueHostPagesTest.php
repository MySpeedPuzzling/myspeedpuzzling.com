<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineVenue;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChangeOnlineRoundJoining;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineJoinCloses;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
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
        // The suggested address ends with a whole word
        self::assertStringEndsWith('/play/riverbend-jigsaw', $crawler->filter('[data-venue-address]')->text());
        self::assertSame(6, strlen($crawler->filter('[data-venue-passcode]')->text()));
        // The address's QR code (the door's own, with its key, is another one - OnlineVenueDoorPagesTest)
        self::assertCount(1, $crawler->filter('.online-venue-qr svg')->reduce(static fn (Crawler $qr): bool => $qr->closest('[data-venue-door-qr]') === null));
        self::assertCount(1, $crawler->filter('dialog:not(#question)'));

        // For a label: the address with the passcode as text, the QR code as files
        $label = (string) $crawler->filter('[data-venue-label] [data-controller="online-join-copy"]')->attr('data-online-join-copy-url-value');
        self::assertStringContainsString("/play/riverbend-jigsaw\nPasscode: ", $label);

        foreach (['png' => "\x89PNG", 'svg' => '<?xml'] as $format => $start) {
            $this->browser->request('GET', (string) $crawler->filter('[data-venue-qr-download="' . $format . '"]')->attr('href'));
            self::assertResponseIsSuccessful();
            self::assertStringStartsWith($start, (string) $this->browser->getResponse()->getContent());
            self::assertStringContainsString('play-riverbend-jigsaw.' . $format, (string) $this->browser->getResponse()->headers->get('Content-Disposition'));
        }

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

        // Without the page's script: a 303 to the answer's words right above the group it came from - never a flash above the page, out of sight
        $this->browser->request('POST', $answer, ['_token' => 'csrf-token', 'decision' => 'yes', 'participant' => 'new']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame($attendance . '#venue-answer', $this->browser->getResponse()->headers->get('Location'));
        self::assertSame('accepted', $this->database->fetchOne('SELECT status FROM online_check_in_request WHERE id = :id', ['id' => $requestId]));
        $crawler = $this->browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-venue-attendance-list] > #venue-answer[data-venue-answer="success"] + #venue-waiting'));
        self::assertStringContainsString('Olivia Online', $crawler->filter('#venue-answer')->text());
        self::assertCount(0, $crawler->filter('[data-flash]'));
        // Said once: the list part never takes it
        self::assertCount(0, $this->browser->request('GET', $attendance)->filter('[data-venue-answer]'));

        $this->browser->request('POST', $attendance . '/take-back/' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, ['_token' => 'csrf-token']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame($attendance . '#venue-answer', $this->browser->getResponse()->headers->get('Location'));
        self::assertNull($this->database->fetchOne('SELECT checked_in_at FROM competition_participant WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]));
        // From a row of no group with an anchor: at the top of the list
        self::assertCount(1, $this->browser->followRedirect()->filter('[data-venue-attendance-list] > #venue-answer[data-venue-answer="success"]:first-child'));

        // The Online timing page links the check-ins
        $crawler = $this->browser->request('GET', '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/links');
        self::assertSame($attendance, $crawler->filter('[data-online-venue-link] a')->attr('href'));
    }

    public function testTwoPeopleOfOneNameAreToldApart(): void
    {
        $venueId = OnlineVenueScene::build($this->database, $this->messageBus);
        $first = OnlineVenueScene::addParticipant($this->database, 'Pat Twin');
        $second = OnlineVenueScene::addParticipant($this->database, 'Pat Twin');
        $this->database->executeStatement("UPDATE competition_participant SET country = 'fr', external_id = 'A-12' WHERE id = :id", ['id' => $first]);
        $this->database->executeStatement('UPDATE competition_participant_round SET table_number = 7 WHERE participant_id = :id', ['id' => $second]);
        $requestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new CheckInToVenue($requestId, $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Pat Twin', null, OnlineToken::generate()));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $attendance = '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance';
        $waiting = $this->browser->request('GET', $attendance)->filter('[data-venue-waiting="' . $requestId . '"]');
        $facts = $waiting->filter('[data-venue-candidate="' . $first . '"] [data-venue-facts]');
        self::assertCount(1, $facts->filter('.fi-fr'));
        self::assertStringContainsString('No. A-12 · Online Round', $facts->text());
        self::assertStringContainsString('Online Round (table 7)', $waiting->filter('[data-venue-candidate="' . $second . '"] [data-venue-facts]')->text());

        // A third Pat Twin needs something more - the page's script is told in JSON and stays in the queue
        $name = $waiting->filter('[data-venue-new-person] input[name="shown_name"]');
        self::assertSame('Pat Twin', $name->attr('value'));
        $answer = ['_token' => 'csrf-token', 'decision' => 'yes', 'participant' => 'new'];
        $this->browser->request('POST', $attendance . '/' . $requestId, $answer + ['shown_name' => 'Pat Twin'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame(['level' => 'warning', 'message' => 'Somebody here has that name already. Add a surname or a city, so that everybody can tell them apart.', 'card' => null], json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
        $this->browser->request('POST', $attendance . '/' . $requestId, $answer + ['shown_name' => 'Pat Twin, Lyon'], server: ['HTTP_ACCEPT' => 'application/json']);
        $said = $this->said();
        self::assertSame('success', $said['level']);
        // Who it was about, as the list calls them now - and the answered row with Undo, the take-back with its question
        self::assertSame('Pat Twin, Lyon is in. Their page opens by itself.', $said['message']);
        $card = new Crawler($said['card'], 'http://localhost/');
        self::assertSame($said['message'], trim($card->filter('[data-venue-answered="in"] p')->text()));
        $undo = $card->filter('form');
        self::assertSame('Take back the check-in of Pat Twin, Lyon?', $undo->attr('data-mng-confirm'));
        self::assertCount(1, $undo->filter('[data-venue-undo]'));

        $this->browser->request('POST', (string) $undo->attr('action'), ['_token' => 'csrf-token'], server: ['HTTP_ACCEPT' => 'application/json']);
        $said = $this->said();
        self::assertSame('Pat Twin, Lyon: check-in taken back. The old link no longer works.', $said['message']);
        self::assertStringNotContainsString('<form', $said['card']);

        self::assertSame('taken_back', $this->database->fetchOne('SELECT status FROM online_check_in_request WHERE id = :id', ['id' => $requestId]));
    }

    public function testTwoPeopleNothingTellsApartAreSaidSo(): void
    {
        $venueId = OnlineVenueScene::build($this->database, $this->messageBus);

        foreach (['Pat Twin', 'Pat Twin', 'Kim Single'] as $name) {
            OnlineVenueScene::addParticipant($this->database, $name);
        }

        $requestId = Uuid::uuid7()->toString();
        $declined = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new CheckInToVenue($requestId, $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Pat Twin', null, OnlineToken::generate()));
        $this->messageBus->dispatch(new CheckInToVenue($declined, $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Kim Singel', null, OnlineToken::generate()));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $attendance = '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance';
        $crawler = $this->browser->request('GET', $attendance);
        self::assertSame(
            'Your list has 2 people called Pat Twin, and nothing on it tells them apart. Ask for something only they know.',
            $crawler->filter('[data-venue-waiting="' . $requestId . '"] [data-venue-alike]')->text(),
        );
        self::assertCount(0, $crawler->filter('[data-venue-waiting="' . $declined . '"] [data-venue-alike]'));

        // A no names the person too, and has nothing to undo
        $this->browser->request('POST', $attendance . '/' . $declined, ['_token' => 'csrf-token', 'decision' => 'no'], server: ['HTTP_ACCEPT' => 'application/json']);
        $said = $this->said();
        self::assertSame('Kim Singel was not let in.', $said['message']);
        self::assertStringContainsString('data-venue-answered="not_in"', $said['card']);
        self::assertStringNotContainsString('<form', $said['card']);
    }

    public function testWhoWasReplacedIsNeitherHereNorMissing(): void
    {
        $venueId = OnlineVenueScene::build($this->database, $this->messageBus);
        $nina = OnlineVenueScene::addParticipant($this->database, 'Nina Tworounds');
        OnlineVenueScene::addSecondRound($this->database, $this->messageBus, [$nina]);

        // Both were here: Arthur gives his only round away, Nina the first of two
        foreach (['Arthur Anonymous', 'Nina Tworounds'] as $name) {
            $this->messageBus->dispatch(new CheckInToVenue(Uuid::uuid7()->toString(), $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, $name, null, OnlineToken::generate()));
        }

        $attendance = '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance';
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (['Sam Stand-in' => ['Arthur Anonymous', OnlineRoundsFixture::PARTICIPANT_ANONYMOUS], 'Tess Stand-in' => ['Nina Tworounds', $nina]] as $substitute => [$original, $originalId]) {
            $requestId = Uuid::uuid7()->toString();
            $this->messageBus->dispatch(new CheckInToVenue($requestId, $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, $substitute, $original, OnlineToken::generate()));
            $this->browser->request('POST', $attendance . '/' . $requestId, [
                '_token' => 'csrf-token',
                'decision' => 'yes',
                'participant' => $originalId,
                'rounds' => [OnlineVenueScene::SOLO],
            ]);
            self::assertResponseStatusCodeSame(303);
        }

        $crawler = $this->browser->request('GET', $attendance);
        $arthur = $crawler->filter('[data-venue-person="' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS . '"]');
        self::assertCount(1, $arthur);
        self::assertCount(1, $crawler->filter('[data-venue-group="replaced"] [data-venue-person="' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS . '"]'));
        self::assertSame('Replaced by Sam Stand-in', $arthur->filter('[data-venue-replaced-by]')->text());
        // Nina still plays the second round: she has arrived, and it says what is hers
        $arrived = $crawler->filter('[data-venue-group="arrived"]');
        self::assertStringContainsString('Arrived (1)', $arrived->text());
        self::assertSame('Replaced by Tess Stand-in. Still plays: Second round', $arrived->filter('[data-venue-person="' . $nina . '"] [data-venue-replaced-by]')->text());
        self::assertSame(['Playing instead of: Arthur Anonymous', 'Playing instead of: Nina Tworounds'], $crawler->filter('[data-venue-group="newcomers"] [data-venue-instead-of]')->each(static fn (Crawler $line): string => $line->text()));

        // Her own page says the same
        $token = $this->database->fetchOne('SELECT online_token FROM competition_participant WHERE id = :id', ['id' => $nina]);
        self::assertIsString($token);
        $page = $this->browser->request('GET', '/en/compete/' . $token);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('You are in Second round, ', $page->filter('[data-compete-only-round]')->eq(0)->text());
    }

    public function testTheVenueIsWhereOrganisersLookForIt(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $attendance = '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance';

        // No venue: nothing to check in to
        self::assertCount(0, $this->browser->request('GET', '/en/manage-event/' . OnlineVenueScene::COMPETITION . '/more')->filter('[data-venue-attendance-link]'));

        OnlineVenueScene::build($this->database, $this->messageBus);
        self::assertSame($attendance, $this->browser->request('GET', '/en/manage-event/' . OnlineVenueScene::COMPETITION . '/more')->filter('[data-venue-attendance-link]')->attr('href'));
        // On the day (the scene's round starts in an hour) on the Overview too
        self::assertSame($attendance, $this->browser->request('GET', '/en/manage-event/' . OnlineVenueScene::COMPETITION)->filter('[data-venue-today] a')->attr('href'));

        // "You organize": the organisation's menu, the event's menu
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $menu = $this->browser->request('GET', '/en/event-actions/organization/' . OrganizationFixture::ORGANIZATION_RIVERBEND);
        self::assertCount(1, $menu->filter('a[href="/en/organization-online-venue/' . OrganizationFixture::ORGANIZATION_RIVERBEND . '"]'));
        $menu = $this->browser->request('GET', '/en/event-actions/competition/' . OnlineVenueScene::COMPETITION);
        self::assertCount(1, $menu->filter('a[href="' . $attendance . '"]'));
    }

    /**
     * "1 person is waiting at check-in" on the control room and the event's Overview: rendered with the page, asked again on
     * the Check-ins page's signal
     */
    public function testHostsAreToldThatSomebodyWaitsAtCheckIn(): void
    {
        // The event's own creator: the organisation comes only with the scene
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $attendance = '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance';
        $waiting = '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/waiting-at-check-in';
        $control = '/en/online-rounds/' . OnlineVenueScene::SOLO . '/control';
        $overview = '/en/manage-event/' . OnlineVenueScene::COMPETITION;

        // Without a venue neither page has the line, and there is nothing to ask for
        self::assertCount(0, $this->browser->request('GET', $control)->filter('[data-venue-waiting-now], [data-controller~="online-venue-waiting"]'));
        $this->browser->request('GET', $waiting);
        self::assertResponseStatusCodeSame(404);

        $venueId = OnlineVenueScene::build($this->database, $this->messageBus);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $topic = '/online-venue/attendance/' . OnlineVenueScene::COMPETITION;

        foreach (['Nobody is waiting at check-in', '1 person is waiting at check-in', '2 people are waiting at check-in'] as $count => $said) {
            foreach ([$control => 'a[data-online-tool="check-ins"]', $overview => '[data-venue-today] .mng-row'] as $page => $line) {
                $crawler = $this->browser->request('GET', $page);
                self::assertResponseIsSuccessful();
                self::assertStringContainsString($said, $crawler->filter($line)->text(), $page);
                self::assertSame([(string) $count], $crawler->filter('[data-online-venue-waiting-target="text"] [data-venue-waiting-now]')->extract(['data-venue-waiting-now']));
                self::assertCount($count > 0 ? 1 : 0, $crawler->filter('[data-venue-waiting-now].is-waiting'));
                self::assertSame([[$waiting, $topic]], $crawler->filter('[data-controller~="online-venue-waiting"]')->extract(['data-online-venue-waiting-url-value', 'data-online-venue-waiting-topic-value']));
                self::assertSame($attendance, $crawler->filter($page === $control ? $line : '[data-venue-today] a')->attr('href'));
            }

            $this->browser->request('GET', $waiting);
            self::assertResponseIsSuccessful();
            self::assertSame($said, strip_tags(trim((string) $this->browser->getResponse()->getContent())));
            self::assertTrue($this->browser->getResponse()->headers->hasCacheControlDirective('no-store'));

            $this->messageBus->dispatch(new CheckInToVenue(Uuid::uuid7()->toString(), $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Stand-in ' . $count, 'Arthur Anonymous', OnlineToken::generate()));
        }

        // A host of another event, and a guest of this one, hears nothing
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', $waiting);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * What the organiser sends out, on the event's Overview ("Get ready") and on the wizard's "All set": the check-in address,
     * from when people can check in, and the passcode - the last one only for the organisation's team
     */
    public function testTheCheckInAddressStandsWhereTheEventIsGotReady(): void
    {
        $overview = '/en/manage-event/' . OnlineVenueScene::COMPETITION;
        $done = '/en/new-event/' . OnlineVenueScene::COMPETITION . '/done';
        $places = [$overview => '[data-get-ready-row="venue_address"]', $done => '[data-wizard-done-venue]'];
        $settings = '/en/organization-online-venue/' . OnlineVenueScene::ORGANIZATION;

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        foreach ($places as $page => $place) {
            self::assertCount(0, $this->browser->request('GET', $page)->filter($place), 'no venue, no address');
            self::assertResponseIsSuccessful();
        }

        OnlineVenueScene::build($this->database, $this->messageBus, open: false);
        $this->database->insert('competition_maintainer', ['competition_id' => OnlineVenueScene::COMPETITION, 'player_id' => PlayerFixture::PLAYER_REGULAR]);

        foreach ([false, true] as $open) {
            if ($open) {
                $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, true));
            }

            // The team, then somebody who helps with this one event only
            foreach ([PlayerFixture::PLAYER_WITH_STRIPE => true, PlayerFixture::PLAYER_REGULAR => false] as $player => $isTeam) {
                TestingLogin::asPlayer($this->browser, $player);

                foreach ($places as $page => $place) {
                    $crawler = $this->browser->request('GET', $page);
                    self::assertResponseIsSuccessful();
                    $card = $crawler->filter($place);
                    self::assertStringEndsWith('/play/' . OnlineVenueScene::SLUG, $card->filter('[data-get-ready-copy-url]')->text());
                    self::assertStringContainsString('from 3 hours before', $card->text());
                    self::assertSame($open === false, str_contains($card->text(), 'Check-in is still closed'));
                    self::assertSame($isTeam ? [OnlineVenueScene::PASSCODE] : [], $card->filter('[data-get-ready-passcode]')->extract(['data-online-join-copy-url-value']));
                    self::assertSame($isTeam, str_contains((string) $this->browser->getResponse()->getContent(), OnlineVenueScene::PASSCODE));
                    self::assertCount($isTeam ? 1 : 0, $card->filter('a[href^="' . $settings . '"]'));

                    if ($page === $done) {
                        // "All set": copying the check-in address is the page's one solid button, the rest outlines
                        self::assertSame(['Copy'], $crawler->filter('main .btn-primary')->each(static fn (Crawler $button): string => trim($button->text())));
                        self::assertCount(1, $card->filter('[data-get-ready-copy] button.btn-primary'));
                    }
                }

                self::assertStringNotContainsString('Once the event is published', $crawler->text(), 'it is published');
                self::assertSame($open ? 'done' : 'todo', $this->browser->request('GET', $overview)->filter($places[$overview])->attr('data-get-ready-state'));
            }
        }

        // The venue lists only what everybody may see, so nothing else is promised a check-in
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (['is_draft = true' => 'Once the event is published', 'approved_at = NULL' => 'an admin has to approve this event first', 'is_draft = false' => 'an admin has to approve this event first'] as $change => $said) {
            $this->database->executeStatement('UPDATE competition SET ' . $change . ' WHERE id = :id', ['id' => OnlineVenueScene::COMPETITION]);
            self::assertStringContainsString($said, $this->browser->request('GET', $overview)->filter($places[$overview])->text(), $change);
        }
    }

    public function testAHostPicksTheRoundsASubstituteTakesOver(): void
    {
        $venueId = OnlineVenueScene::build($this->database, $this->messageBus);
        $second = OnlineVenueScene::addSecondRound($this->database, $this->messageBus, [OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE participant_id = :id AND round_id = :round', [
            'team' => OnlineVenueScene::enter($this->database, $second, [OnlineVenueScene::addParticipant($this->database, 'Rosa Field')], together: true),
            'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS,
            'round' => $second,
        ]);
        $bothId = Uuid::uuid7()->toString();
        $oneId = Uuid::uuid7()->toString();
        $accountId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new CheckInToVenue($bothId, $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Sam Stand-in', 'Arthur Anonymous', OnlineToken::generate()));
        $this->messageBus->dispatch(new CheckInToVenue($oneId, $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Tess Stand-in', 'Nora Notoken', OnlineToken::generate()));
        $this->messageBus->dispatch(new CheckInToVenue($accountId, $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Olivia Online', null, OnlineToken::generate()));
        // Nora plays the second round only
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]);
        $this->database->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, result_did_not_start) VALUES (:id, :participant, :round, false)',
            ['id' => Uuid::uuid7()->toString(), 'participant' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, 'round' => $second],
        );

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $attendance = '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance';
        $crawler = $this->browser->request('GET', $attendance);
        self::assertResponseIsSuccessful();

        // Two rounds: a choice, the next one ticked
        $boxes = $crawler->filter('[data-venue-waiting="' . $bothId . '"] [data-venue-rounds] input[name="rounds[]"]');
        self::assertSame([OnlineVenueScene::SOLO, $second], $boxes->extract(['value']));
        self::assertNotNull($boxes->eq(0)->attr('checked'));
        self::assertNull($boxes->eq(1)->attr('checked'));
        // ... and what is left to tick can not be missed: how many, and whom nobody would play with
        $choice = $crawler->filter('[data-venue-waiting="' . $bothId . '"] [data-venue-rounds]');
        self::assertSame('Rounds to take over: 2. Tick every one this person will play.', trim($choice->filter('[data-venue-rounds-count]')->text()));
        self::assertStringStartsWith('Second round with Rosa Field', trim($choice->filter('label')->eq(1)->text()));

        // One round: no choice, only that round
        $one = $crawler->filter('[data-venue-waiting="' . $oneId . '"]');
        self::assertCount(0, $one->filter('[data-venue-rounds]'));
        self::assertStringContainsString('Second round', $one->filter('[data-venue-only-round]')->text());
        self::assertSame($second, $one->filter('input[name="rounds[]"]')->attr('value'));

        // A name that belongs to an account: said in plain words, and a yes is a second person
        $account = $crawler->filter('[data-venue-waiting="' . $accountId . '"]');
        self::assertStringContainsString('adds a second person', $account->filter('[data-venue-account-name]')->text());
        self::assertNotNull($account->filter('[data-venue-let-in-as]')->attr('disabled'));
        self::assertCount(1, $account->filter('[data-venue-let-in-new]'));
        self::assertCount(0, $one->filter('[data-venue-account-name]'));

        // Nothing ticked changes nothing; the second round alone leaves Arthur the first
        $answer = ['_token' => 'csrf-token', 'decision' => 'yes', 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS];
        $this->browser->request('POST', $attendance . '/' . $bothId, $answer);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('pending', $this->database->fetchOne('SELECT status FROM online_check_in_request WHERE id = :id', ['id' => $bothId]));

        $this->browser->request('POST', $attendance . '/' . $bothId, $answer + ['rounds' => [$second]]);
        self::assertSame('accepted', $this->database->fetchOne('SELECT status FROM online_check_in_request WHERE id = :id', ['id' => $bothId]));
        self::assertSame(
            [OnlineVenueScene::SOLO],
            $this->database->fetchFirstColumn('SELECT round_id FROM competition_participant_round WHERE participant_id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]),
        );
    }

    /**
     * An open link and nobody on the organiser's list (venue.md §3 "As built: an event without a list"): who walked in has
     * arrived, a waiting name nothing matches is a "New name", and a substitute finds nobody to take over from
     */
    public function testAnEventWithAnOpenLinkAndNoListUsesNoListWords(): void
    {
        $venueId = OnlineVenueScene::build($this->database, $this->messageBus);
        // An open link lets strangers in only at a door that takes anyone (venue.md "As built: the door" - Balanced sends them to a host)
        OnlineVenueScene::door($this->messageBus, OnlineVenueScene::anyoneWithThePasscode());
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
        $this->messageBus->dispatch(new ChangeOnlineRoundJoining(OnlineVenueScene::COMPETITION, OnlineVenueScene::SOLO, true, OnlineJoinCloses::AtStart));
        // Everybody of the fixture came by the join link: the organiser has no list
        $this->database->executeStatement("UPDATE competition_participant SET source = 'join_link' WHERE competition_id = :id", ['id' => OnlineVenueScene::COMPETITION]);

        // A walk-in joins at once by the open link
        $this->messageBus->dispatch(new CheckInToVenue(Uuid::uuid7()->toString(), $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Zoe Walkin', null, OnlineToken::generate()));
        $zoe = $this->database->fetchOne("SELECT id FROM competition_participant WHERE name = 'Zoe Walkin'");
        self::assertIsString($zoe);

        // The round takes nobody new any more: a new name waits, and so does somebody playing instead of a stranger
        $this->messageBus->dispatch(new ChangeOnlineRoundJoining(OnlineVenueScene::COMPETITION, OnlineVenueScene::SOLO, false, OnlineJoinCloses::AtStart));
        $late = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new CheckInToVenue($late, $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Liam Late', null, OnlineToken::generate()));
        $standIn = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new CheckInToVenue($standIn, $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Mia Standin', 'Nobody Known', OnlineToken::generate()));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $attendance = '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance';
        $crawler = $this->browser->request('GET', $attendance);
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('[data-venue-group="arrived"] [data-venue-person="' . strtolower($zoe) . '"]'));
        self::assertCount(0, $crawler->filter('[data-venue-group="newcomers"]'));
        self::assertStringContainsString('somebody here has the same or a similar name', $crawler->filter('#venue-waiting')->text());
        self::assertSame('New name', $crawler->filter('[data-venue-waiting="' . $late . '"] [data-venue-new-name]')->text());
        self::assertCount(0, $crawler->filter('[data-venue-waiting="' . $standIn . '"] [data-venue-new-name]'));
        self::assertStringStartsWith('Nobody can take over: your event has no list', $crawler->filter('[data-venue-waiting="' . $standIn . '"] [data-venue-instead-unknown]')->text());
        // The same in the live refresh
        $list = $this->browser->request('GET', $attendance . '?part=list');
        self::assertCount(1, $list->filter('[data-venue-group="arrived"] [data-venue-person="' . strtolower($zoe) . '"]'));
        self::assertCount(0, $list->filter('[data-venue-group="newcomers"]'));
        // No other word of a list the event does not have
        $words = $crawler->filter('main')->text() . ' ' . $list->text();
        foreach (['your list', 'on the list', 'to the list'] as $listWord) {
            self::assertStringNotContainsStringIgnoringCase($listWord, $words);
        }

        // One person on the organiser's list: the list words are back
        OnlineVenueScene::addParticipant($this->database, 'Lena Listed');
        $crawler = $this->browser->request('GET', $attendance);
        self::assertCount(1, $crawler->filter('[data-venue-group="newcomers"] [data-venue-person="' . strtolower($zoe) . '"]'));
        self::assertCount(0, $crawler->filter('[data-venue-new-name]'));
        self::assertStringStartsWith('Nobody on the list has that name', $crawler->filter('[data-venue-waiting="' . $standIn . '"] [data-venue-instead-unknown]')->text());
    }

    /**
     * Nobody going yet and the join link on: no list either - the first person waiting is a "New name"
     */
    public function testAnOpenLinkWithNobodyGoingYetUsesNoListWords(): void
    {
        $venueId = OnlineVenueScene::build($this->database, $this->messageBus);
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
        $this->messageBus->dispatch(new ChangeOnlineRoundJoining(OnlineVenueScene::COMPETITION, OnlineVenueScene::SOLO, false, OnlineJoinCloses::AtStart));
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE competition_id = :id', ['id' => OnlineVenueScene::COMPETITION]);
        $early = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new CheckInToVenue($early, $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Ada Early', null, OnlineToken::generate()));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance');
        self::assertResponseIsSuccessful();
        self::assertSame('New name', $crawler->filter('[data-venue-waiting="' . $early . '"] [data-venue-new-name]')->text());
        self::assertCount(0, $crawler->filter('[data-venue-group="newcomers"], [data-venue-person]'));
        self::assertStringContainsString('somebody here has the same or a similar name', $crawler->filter('#venue-waiting')->text());
    }

    /**
     * What the page's script was told about an answer that did something
     *
     * @return array{level: string, message: string, card: string}
     */
    private function said(): array
    {
        $said = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($said);
        self::assertIsString($said['level']);
        self::assertIsString($said['message']);
        self::assertIsString($said['card']);

        return ['level' => $said['level'], 'message' => $said['message'], 'card' => $said['card']];
    }
}
