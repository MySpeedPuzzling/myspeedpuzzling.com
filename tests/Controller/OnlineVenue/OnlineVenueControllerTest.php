<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineVenue;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\OnlineVenue\OnlineVenueController;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\EventPhotoSeeding;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\BusyOnceLockStore;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\UnofficialResults\UnofficialResultsScene;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Cookie as ResponseCookie;
use SpeedPuzzling\Web\Tests\OnlineGiveaways\OnlineGiveawaysScene;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The online venue's guest pages (docs/features/online-competitions/venue.md §3, §8): the address without a language,
 * an unknown address, the form, a wrong passcode and a closed venue answering the same, in at once with the browser's
 * cookie, coming back by it (also after the round), waiting for a host and the yes arriving, the choice of the event
 * (one, several, none) and the lasting results link. HTTPS on: the cookies are Secure.
 */
final class OnlineVenueControllerTest extends WebTestCase
{
    private const string PAGE = '/en/play/' . OnlineVenueScene::SLUG;

    private KernelBrowser $browser;
    private Connection $database;
    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        TurnstileHttpMock::reset();
        $this->browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);
        $this->database = self::getContainer()->get(Connection::class);
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        // Under the default door, Balanced (the door itself: OnlineVenueDoorPagesTest); a test about people nobody has on
        // the list sets the door that takes them
        OnlineVenueScene::build($this->database, $this->messageBus);
    }

    public function testTheAddressWithoutALanguageLeadsToThePageAndAnUnknownOneNowhere(): void
    {
        $this->browser->request('GET', '/play/' . OnlineVenueScene::SLUG, server: ['HTTP_ACCEPT_LANGUAGE' => 'cs']);
        self::assertResponseStatusCodeSame(302);
        self::assertSame('/hrat/' . OnlineVenueScene::SLUG, $this->browser->getResponse()->headers->get('Location'));

        $crawler = $this->browser->request('GET', '/en/play/no-such-venue');
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $crawler->filter('[data-venue-state="not_found"]'));

        // Any case of the address leads to its one spelling
        $this->browser->request('GET', '/en/play/RiverBend');
        self::assertResponseStatusCodeSame(301);
    }

    /**
     * venue.md "As built: A1": a door, not a website page. Every puzzler page of the venue stands without the site's
     * header and footer, with one quiet way out (the logo) and the language on the web; in the apps neither (the native
     * bar is the frame). The check-in shows one big button: "Send your time" (and the rest nobody needs to come in)
     * wait under the one quiet "Other options", while the page after the round keeps it in view.
     */
    public function testTheVenuePagesAreADoorWithOneWayOutAndOtherOptionsHoldWhatFewNeed(): void
    {
        $frameOnly = function (string $state, bool $web = true): void {
            $crawler = $this->browser->getCrawler();
            self::assertCount(1, $crawler->filter('[data-venue-state="' . $state . '"]'), $state);
            self::assertCount(0, $crawler->filter('header.sticky-top, footer.site-footer, .footer-main'), $state . ': no site header or footer');
            self::assertCount(1, $crawler->filter('[data-venue-frame]'), $state);
            self::assertCount($web ? 1 : 0, $crawler->filter('[data-venue-frame] a[data-venue-frame-home][href="/"]'), $state . ': the way out');
            self::assertCount($web ? 1 : 0, $crawler->filter('[data-venue-frame-language]'), $state . ': the language');
        };

        // Welcome back - their page, nothing more
        $this->keepCookie(OnlineVenueCookie::NAME, OnlineRoundsFixture::TOKEN_ANONYMOUS);
        $this->browser->request('GET', self::PAGE);
        $frameOnly('welcome_back');
        $this->browser->getCookieJar()->clear();

        // The check-in: one big button, its one quiet "Other options"
        UnofficialResultsScene::ended($this->database, OnlineVenueScene::SOLO);
        $tonight = $this->addOnlineEvent('Riverbend Night Two', 60);
        $crawler = $this->browser->request('GET', self::PAGE);
        $frameOnly('form');
        self::assertCount(1, $crawler->filter('form[data-venue-form] [data-venue-submit]'));
        self::assertCount(1, $crawler->filter('[data-venue-more]'), 'One "Other options"');
        self::assertSame('Other options', trim($crawler->filter('[data-venue-more] > summary')->text()));
        self::assertNull($crawler->filter('[data-venue-more]')->attr('open'));
        self::assertCount(1, $crawler->filter('[data-unofficial-send-link]'), 'Said once');
        self::assertSame(self::PAGE . '/send-your-time', $crawler->filter('[data-venue-more] [data-unofficial-send-link] a')->attr('href'));
        self::assertCount(1, $crawler->filter('[data-venue-more] [data-venue-instead]'));
        self::assertSame($tonight, $crawler->filter('input[name="event"]')->attr('value'));

        // In the app: no bar of ours, never a second Back
        $this->browser->request('GET', self::PAGE, server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button auth-state top-bar nav-badges]']);
        $frameOnly('form', web: false);

        // Waiting for a host
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Olivia Online', 'event' => $tonight]));
        $wait = $this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE);
        self::assertNotNull($wait);
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());
        $this->browser->request('GET', self::PAGE);
        $frameOnly('waiting');
        $this->browser->getCookieJar()->clear();

        $this->browser->request('GET', self::PAGE . '/send-your-time');
        $frameOnly('send-time');

        // Nothing now - a page without a check-in keeps "Send your time" in view
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE competition_id = :id", ['id' => $tonight]);
        $crawler = $this->browser->request('GET', self::PAGE);
        $frameOnly('nothing_now');
        self::assertCount(1, $crawler->filter('[data-unofficial-send-link]'));
        self::assertCount(0, $crawler->filter('[data-venue-more] [data-unofficial-send-link]'));

        $this->browser->request('GET', '/en/play/no-such-venue');
        $frameOnly('not_found');
    }

    public function testAWrongPasscodeAndAClosedVenueAnswerTheSameAndTheRightOneLetsTheGuestIn(): void
    {
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSame('noindex', $this->browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertCount(1, $crawler->filter('input[name="passcode"]'));
        self::assertCount(1, $crawler->filter('[data-turnstile-target="widget"]'));
        // The list's names never reach a guest
        self::assertStringNotContainsString('Arthur Anonymous', (string) $this->browser->getResponse()->getContent());

        // Without the robot check: nothing happens
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'cf-turnstile-response' => '']));
        self::assertResponseStatusCodeSame(422);

        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => 'wrong one']));
        self::assertResponseStatusCodeSame(422);
        $wrong = $this->browser->getCrawler()->filter('[data-venue-error="passcode"]')->text();

        $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, false));
        $crawler = $this->browser->request('GET', self::PAGE);
        // A closed venue looks the same before the passcode
        self::assertCount(1, $crawler->filter('input[name="passcode"]'));
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame($wrong, $this->browser->getCrawler()->filter('[data-venue-error="passcode"]')->text());
        self::assertSame(0, $this->checkIns());

        $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, true));
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous']));
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->browser->getResponse()->headers->get('Location'));

        $cookie = $this->responseCookie(OnlineVenueCookie::NAME, self::PAGE);
        self::assertNotNull($cookie);
        self::assertSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $cookie->getValue());
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('lax', $cookie->getSameSite());
        // The venue's own pages get it and no other one - the pairing page reads no cookie (venue.md §4)
        $paths = array_map(
            static fn (ResponseCookie $one): string => $one->getPath(),
            array_filter($this->browser->getResponse()->headers->getCookies(), static fn (ResponseCookie $one): bool => $one->getName() === OnlineVenueCookie::NAME),
        );
        sort($paths);
        self::assertSame(['/de/play/riverbend', '/en/play/riverbend', '/es/play/riverbend', '/fr/play/riverbend', '/hrat/riverbend', '/ja/play/riverbend', '/play/riverbend'], $paths);

        // Coming back with the same browser - also once the round is long over
        $this->keepCookie(OnlineVenueCookie::NAME, OnlineRoundsFixture::TOKEN_ANONYMOUS);
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '3 days' WHERE id = :id", ['id' => OnlineVenueScene::SOLO]);
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-venue-state="welcome_back"]'));
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS, $crawler->filter('[data-venue-compete]')->attr('href'));

        // "Not you?" says first what it costs, then forgets it
        self::assertStringContainsString('the organiser has to let you in again', $crawler->filter('[data-venue-not-you] p')->text());
        self::assertCount(1, $crawler->filter('[data-venue-not-you] [data-venue-forget]'));
        $this->browser->request('POST', self::PAGE, ['action' => 'forget']);
        self::assertResponseStatusCodeSame(303);
        self::assertNotNull($this->responseCookie(OnlineVenueCookie::NAME, self::PAGE));
    }

    public function testANameThatNeedsAHostWaitsAndTheYesArrives(): void
    {
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Olivia Online']));
        self::assertResponseStatusCodeSame(303);
        self::assertSame(self::PAGE, $this->browser->getResponse()->headers->get('Location'));
        $wait = $this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE);
        self::assertNotNull($wait);
        // Never a guest's link for an account holder's row
        self::assertNull($this->responseCookie(OnlineVenueCookie::NAME, self::PAGE));
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());

        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-venue-state="waiting"]'));
        $html = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('account', strtolower($crawler->filter('[data-venue-state="waiting"] section')->text()));
        self::assertStringNotContainsString(OnlineRoundsFixture::TOKEN_CONNECTED, $html);

        $this->browser->request('GET', self::PAGE . '/status');
        self::assertSame('{"status":"pending"}', $this->browser->getResponse()->getContent());

        // The host lets them in as a new person - the waiting browser follows
        $requestId = $this->database->fetchOne('SELECT id FROM online_check_in_request WHERE wait_token = :token', ['token' => $wait->getValue()]);
        self::assertIsString($requestId);
        $this->messageBus->dispatch(new AnswerVenueCheckInRequest(OnlineVenueScene::COMPETITION, $requestId, PlayerFixture::PLAYER_WITH_STRIPE, true, shownName: 'Olivia Online, Leeds'));

        $this->browser->request('GET', self::PAGE . '/status');
        self::assertSame('{"status":"answered"}', $this->browser->getResponse()->getContent());

        $this->browser->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame(303);
        self::assertStringStartsWith('/en/compete/', (string) $this->browser->getResponse()->headers->get('Location'));
        self::assertNotNull($this->responseCookie(OnlineVenueCookie::NAME, self::PAGE));
    }

    public function testAHostsNoShowsTheFormAgainWithoutSayingWhy(): void
    {
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Olivia Online']));
        $wait = $this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE);
        self::assertNotNull($wait);
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());
        $requestId = $this->database->fetchOne('SELECT id FROM online_check_in_request WHERE wait_token = :token', ['token' => $wait->getValue()]);
        self::assertIsString($requestId);
        $this->messageBus->dispatch(new AnswerVenueCheckInRequest(OnlineVenueScene::COMPETITION, $requestId, PlayerFixture::PLAYER_WITH_STRIPE, false));

        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-venue-notice]'));
        self::assertCount(1, $crawler->filter('input[name="passcode"]'));
        self::assertNotNull($this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE));
    }

    public function testStartingOverLeavesTheQueueAndAYesIsNoStandingKey(): void
    {
        // "Start over" while waiting: the hosts' queue drops the check-in
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Quinn Newcomer']));
        $wait = $this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE);
        self::assertNotNull($wait);
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());
        $this->browser->request('POST', self::PAGE, ['action' => 'forget']);
        self::assertSame('withdrawn', $this->database->fetchOne('SELECT status FROM online_check_in_request WHERE wait_token = :token', ['token' => $wait->getValue()]));

        // A yes opens the personal link until the first round starts, and for an hour after it was given ...
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Rowan Newcomer']));
        $wait = $this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE);
        self::assertNotNull($wait);
        $requestId = $this->database->fetchOne('SELECT id FROM online_check_in_request WHERE wait_token = :token', ['token' => $wait->getValue()]);
        self::assertIsString($requestId);
        $this->messageBus->dispatch(new AnswerVenueCheckInRequest(OnlineVenueScene::COMPETITION, $requestId, PlayerFixture::PLAYER_WITH_STRIPE, true, null));
        $longAgo = (new DateTimeImmutable(TestClock::FROZEN_NOW))->modify('-' . (OnlineVenueController::ANSWER_OPENS_MINUTES + 1) . ' minutes');
        $this->database->executeStatement('UPDATE online_check_in_request SET decided_at = :at WHERE id = :id', ['at' => $longAgo->format('Y-m-d H:i:s'), 'id' => $requestId]);
        $this->database->executeStatement('UPDATE competition_participant SET online_token_created_at = :at WHERE id = (SELECT participant_id FROM online_check_in_request WHERE id = :id)', ['at' => $longAgo->format('Y-m-d H:i:s'), 'id' => $requestId]);

        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());
        $this->browser->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame(303);
        $this->browser->getCookieJar()->clear();

        OnlineVenueScene::start($this->database, OnlineVenueScene::SOLO);
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-venue-notice]'));
        self::assertCount(1, $crawler->filter('input[name="passcode"]'));

        // ... (a late yes, the round already running, works for that hour too)
        $this->database->executeStatement('UPDATE online_check_in_request SET decided_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $requestId]);
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());
        $this->browser->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame(303);
        $this->browser->getCookieJar()->clear();

        // ... not to a link made after it ("New link") ...
        $this->database->executeStatement('UPDATE online_check_in_request SET decided_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $requestId]);
        $later = (new DateTimeImmutable(TestClock::FROZEN_NOW))->modify('+1 minutes');
        $this->database->executeStatement('UPDATE competition_participant SET online_token_created_at = :at WHERE id = (SELECT participant_id FROM online_check_in_request WHERE id = :id)', ['at' => $later->format('Y-m-d H:i:s'), 'id' => $requestId]);
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());
        $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        // ... and only while the guest's row is linked to no account
        $this->database->executeStatement('UPDATE competition_participant SET online_token_created_at = ' . TestClock::SQL_NOW . ' WHERE id = (SELECT participant_id FROM online_check_in_request WHERE id = :id)', ['id' => $requestId]);
        $this->database->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = (SELECT participant_id FROM online_check_in_request WHERE id = :id)', ['player' => PlayerFixture::PLAYER_ADMIN, 'id' => $requestId]);
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());
        $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
    }

    public function testASignedInPlayerOnTheListIsInWithOneTapAndKeepsNoCookie(): void
    {
        // The passcode from everybody (under Balanced a proven place asks none: OnlineVenueDoorPagesTest)
        OnlineVenueScene::door($this->messageBus, OnlineVenueScene::anyoneWithThePasscode());
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-venue-you]'));
        self::assertCount(0, $crawler->filter('input[name="name"]'));
        self::assertCount(0, $crawler->filter('[data-turnstile-target="widget"]'));

        $this->browser->request('POST', self::PAGE, ['_token' => 'csrf-token', 'action' => 'check_in', 'passcode' => OnlineVenueScene::PASSCODE]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED, $this->browser->getResponse()->headers->get('Location'));
        self::assertNull($this->responseCookie(OnlineVenueCookie::NAME, self::PAGE));
    }

    /**
     * venue.md "As built: A1": with several open, "Which one are you here for?" comes first - big buttons, the start
     * nearest to now on top (one that began 30 minutes ago before one in an hour), nothing preselected, no form yet.
     * A button is a plain link to ?event=; its form names that one event only. A form whose event is gone asks again.
     */
    public function testSeveralEventsAskWhichOneFirstNearestStartOnTopNothingPreselected(): void
    {
        $second = $this->addOnlineEvent('Riverbend Night Two', 120);
        $soon = $this->addOnlineEvent('Riverbend Sprint', 20);
        $begun = $this->addOnlineEvent('Riverbend Early Bird', -30);
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-venue-state="choose"]'));
        self::assertSame('Which one are you here for?', $crawler->filter('[data-venue-choose] h2')->text());
        self::assertSame([$soon, $begun, OnlineVenueScene::COMPETITION, $second], $crawler->filter('[data-venue-event-choice]')->extract(['data-venue-event-choice']));
        self::assertSame(self::PAGE . '?event=' . $soon, $crawler->filter('[data-venue-event-choice]')->first()->attr('href'));
        // Nothing chosen for them: no form, no field, no radio, no sign-in before the choice
        self::assertCount(0, $crawler->filter('form[data-venue-form], input[name="event"], input[name="passcode"], [data-venue-sign-in-first]'));
        self::assertStringContainsString('Riverbend Sprint', $crawler->filter('[data-venue-event-choice]')->first()->text());
        self::assertNotNull($crawler->filter('[data-venue-event-choice] time[data-venue-own-time]')->first()->attr('datetime'), 'The start in the puzzler\'s own zone (venue_own_time_controller.js)');

        // A button: the form of that one event, its sign-in coming back to it
        $crawler = $this->browser->request('GET', self::PAGE . '?event=' . $second);
        self::assertCount(1, $crawler->filter('[data-venue-state="form"]'));
        self::assertSame('Riverbend Night Two', $crawler->filter('[data-venue-event]')->text());
        self::assertSame($second, $crawler->filter('input[name="event"]')->attr('value'));
        self::assertSame('hidden', $crawler->filter('input[name="event"]')->attr('type'));
        parse_str((string) parse_url((string) $crawler->filter('[data-venue-sign-in]')->attr('href'), PHP_URL_QUERY), $signIn);
        self::assertSame(self::PAGE . '?event=' . $second, $signIn['return'] ?? null);
        // Another one is under "Other options"
        self::assertSame(self::PAGE . '?choose=1', $crawler->filter('[data-venue-more] [data-venue-other-events] a')->attr('href'));

        // A form of an event no longer open: the choice again, with the words, never a guess
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'event' => Uuid::uuid7()->toString()]));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-venue-state="choose"] [data-venue-error="event"]'));
        self::assertSame(0, $this->checkIns());

        // The second one chosen
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'event' => $second]));
        self::assertResponseStatusCodeSame(303);
        // Arthur is not on the second event's list and its join link is off: a host
        self::assertSame(self::PAGE, $this->browser->getResponse()->headers->get('Location'));

        // All out of the window: the next date
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE competition_id IN (:a, :b, :c, :d)", ['a' => OnlineVenueScene::COMPETITION, 'b' => $second, 'c' => $soon, 'd' => $begun]);
        $this->browser->getCookieJar()->clear();
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-venue-state="nothing_now"]'));
        self::assertSame('Online Test Cup', $crawler->filter('[data-venue-next]')->text());
    }

    public function testAFinishedEventComesLastAndIsNeverPreselected(): void
    {
        $tonight = $this->addOnlineEvent('Riverbend Night Two', 120);
        // The first one started two hours ago and its 90 minutes are over
        OnlineVenueScene::start($this->database, OnlineVenueScene::SOLO, '2 hours');
        $this->database->executeStatement('UPDATE competition_round SET minutes_limit = 90 WHERE id = :id', ['id' => OnlineVenueScene::SOLO]);

        // The only one still on: straight to its form - the finished one is under "Other options" (another competition)
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-venue-state="form"]'));
        self::assertSame($tonight, $crawler->filter('input[name="event"]')->attr('value'));
        $other = (string) $crawler->filter('[data-venue-more] [data-venue-other-events] a')->attr('href');
        // The start beside its name
        self::assertStringContainsString('2026', $crawler->filter('[data-venue-event-start]')->text());

        // "Another competition" lands on the choice - never this same form again (the only one on would be picked)
        $landed = $this->browser->request('GET', $other);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $landed->filter('[data-venue-state="choose"]'));
        self::assertSame([$tonight, OnlineVenueScene::COMPETITION], $landed->filter('[data-venue-event-choice]')->extract(['data-venue-event-choice']));
        self::assertSame(self::PAGE . '?event=' . OnlineVenueScene::COMPETITION, $landed->filter('[data-venue-event-choice]')->last()->attr('href'));

        // The choice lists the finished one last, said so
        $this->addOnlineEvent('Riverbend Night Three', 150);
        $choices = $this->browser->request('GET', self::PAGE)->filter('[data-venue-event-choice]');
        self::assertSame(OnlineVenueScene::COMPETITION, $choices->last()->attr('data-venue-event-choice'));
        self::assertSame($tonight, $choices->first()->attr('data-venue-event-choice'));
        self::assertStringContainsString('finished', $choices->last()->text());
        // ... and out of the window again
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE competition_id IN (SELECT id FROM competition WHERE name = 'Riverbend Night Three')");

        // Both over: no form any more, the way to the results - the last one first
        $this->database->executeStatement("UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_started_at = " . TestClock::SQL_NOW . ', stopwatch_stopped_at = ' . TestClock::SQL_NOW . ' WHERE competition_id = :id', ['id' => $tonight]);
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-venue-state="event_over"]'));
        self::assertCount(0, $crawler->filter('input[name="passcode"]'));
        $links = $crawler->filter('[data-venue-event-page]')->extract(['href']);
        self::assertCount(2, $links);
        self::assertSame('/en/events/venue-' . substr($tonight, -8), $links[0]);
        $this->browser->request('GET', $links[0]);
        self::assertResponseIsSuccessful();
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->checkIns());

        // Who was there still finds their own page
        $this->keepCookie(OnlineVenueCookie::NAME, OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertCount(1, $this->browser->request('GET', self::PAGE)->filter('[data-venue-state="welcome_back"]'));
    }

    public function testASecondTapOnCheckInLeadsWhereTheFirstOneDid(): void
    {
        $formKey = (string) $this->browser->request('GET', self::PAGE)->filter('input[name="form_key"]')->attr('value');
        self::assertTrue(OnlineToken::looksValid($formKey));
        // Every page has a secret of its own
        self::assertNotSame($formKey, $this->browser->request('GET', self::PAGE)->filter('input[name="form_key"]')->attr('value'));

        $fields = $this->fields(['name' => 'Arthur Anonymous', 'form_key' => $formKey, 'cf-turnstile-response' => TurnstileHttpMock::SINGLE_USE_VENUE_TOKEN]);

        // The page shown again after a mistake keeps it
        $this->browser->request('POST', self::PAGE, ['passcode' => 'wrong one', 'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN] + $fields);
        self::assertSame($formKey, $this->browser->getCrawler()->filter('input[name="form_key"]')->attr('value'));
        TurnstileHttpMock::reset();

        foreach (['first', 'second'] as $tap) {
            $this->browser->request('POST', self::PAGE, $fields);
            self::assertResponseStatusCodeSame(303, $tap);
            self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->browser->getResponse()->headers->get('Location'), $tap);
            self::assertSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->responseCookie(OnlineVenueCookie::NAME, self::PAGE)?->getValue(), $tap);
            $this->browser->getCookieJar()->clear();
        }

        // One check-in, one robot check: the second tap's token is the used one
        self::assertSame(1, $this->checkIns());
        self::assertCount(1, TurnstileHttpMock::requestBodies());

        // The form's secret is no way around the robot check, nor around the passcode
        $this->browser->request('POST', self::PAGE, ['name' => 'Nora Notoken'] + $fields);
        self::assertResponseStatusCodeSame(422);
        $this->browser->request('POST', self::PAGE, ['passcode' => 'wrong one'] + $fields);
        self::assertResponseStatusCodeSame(422);
        self::assertStringNotContainsString(OnlineRoundsFixture::TOKEN_ANONYMOUS, (string) $this->browser->getResponse()->getContent());
        self::assertSame(1, $this->checkIns());
    }

    /**
     * Two requests of one form at the same moment: the second waits until the first is done, and then repeats its outcome -
     * without asking the robot check, whose token the first one used up
     */
    public function testTheSecondOfTwoParallelRequestsWaitsForTheFirst(): void
    {
        $formKey = OnlineToken::generate();
        $venueId = $this->database->fetchOne('SELECT id FROM online_venue');
        self::assertIsString($venueId);
        // A kernel whose locks nobody has used yet
        self::ensureKernelShutdown();
        $this->browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);
        // The first one is in its handler while the second asks for the form's lock
        $store = new BusyOnceLockStore(new InMemoryStore(), static fn (): mixed => self::getContainer()->get(MessageBusInterface::class)->dispatch(new CheckInToVenue(
            checkInId: Uuid::uuid7()->toString(),
            venueId: $venueId,
            competitionId: OnlineVenueScene::COMPETITION,
            passcode: OnlineVenueScene::PASSCODE,
            playerId: null,
            typedName: 'Arthur Anonymous',
            insteadOfName: null,
            waitToken: $formKey,
        )));
        self::getContainer()->set('lock.default.factory', new LockFactory($store));

        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'form_key' => $formKey, 'cf-turnstile-response' => 'used up']));
        self::assertTrue($store->wasBusy);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->browser->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->checkIns());
        self::assertSame([], TurnstileHttpMock::requestBodies());
    }

    public function testASecondTapOnANameThatNeedsAHostWaitsOnce(): void
    {
        $fields = $this->fields(['name' => 'Olivia Online', 'form_key' => OnlineToken::generate(), 'cf-turnstile-response' => TurnstileHttpMock::SINGLE_USE_VENUE_TOKEN]);

        foreach (['first', 'second'] as $tap) {
            $this->browser->request('POST', self::PAGE, $fields);
            self::assertResponseStatusCodeSame(303, $tap);
            self::assertSame($fields['form_key'], $this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE)?->getValue(), $tap);
            $this->browser->getCookieJar()->clear();
        }

        self::assertSame(1, $this->checkIns());
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, $fields['form_key']);
        $crawler = $this->browser->request('GET', self::PAGE);
        // What they typed, and the way to fix it
        self::assertSame('Olivia Online', $crawler->filter('[data-venue-typed-name]')->text());
        self::assertSame('Fix my name', $crawler->filter('[data-venue-forget]')->text());
        self::assertNotNull($crawler->filter('[data-venue-offline]')->attr('hidden'));
        // The secret is in no page but the form's own
        self::assertStringNotContainsString($fields['form_key'], (string) $this->browser->getResponse()->getContent());

        // Fixed: the request is gone from the queue, the form is there again
        $this->browser->request('POST', self::PAGE, ['action' => 'forget']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('withdrawn', $this->database->fetchOne('SELECT status FROM online_check_in_request'));
    }

    public function testAPlayerWhoIsInAlreadyComesBackWithoutThePasscode(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('POST', self::PAGE, $this->fields([]));
        $location = $this->browser->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/en/compete/', (string) $location);

        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-venue-state="welcome_back"]'));
        self::assertSame($location, $crawler->filter('[data-venue-compete]')->attr('href'));
        self::assertCount(0, $crawler->filter('[data-venue-not-you]'));
        self::assertCount(0, $crawler->filter('[data-venue-giveaway-won]'), 'No win, no line');

        // A giveaway win waiting for the choice (venue-parts.md §6): the line leads to the personal link
        OnlineGiveawaysScene::seed($this->database, prize: null);
        $won = $this->browser->request('GET', self::PAGE)->filter('[data-venue-giveaway-won]');
        self::assertCount(1, $won);
        self::assertStringContainsString('You won a giveaway', $won->text());
        self::assertSame($location, $won->filter('a')->attr('href'));
        // "I'm playing instead of someone" stays reachable
        $crawler = $this->browser->request('GET', (string) $crawler->filter('[data-venue-instead-link] a')->attr('href'));
        self::assertCount(1, $crawler->filter('input[name="instead_of"]'));

        // A host took it back: the passcode and a host again
        $participant = $this->database->fetchOne('SELECT id FROM competition_participant WHERE player_id = :player AND competition_id = :competition', ['player' => PlayerFixture::PLAYER_REGULAR, 'competition' => OnlineVenueScene::COMPETITION]);
        self::assertIsString($participant);
        $this->messageBus->dispatch(new TakeBackVenueCheckIn(OnlineVenueScene::COMPETITION, $participant, PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertCount(1, $this->browser->request('GET', self::PAGE)->filter('[data-venue-state="form"]'));

        // On the list, not here yet - and a host of the event: their host card first, the form one tap away
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-venue-state="host"]'));
        self::assertCount(1, $this->browser->request('GET', (string) $crawler->filter('[data-venue-take-part] a')->attr('href'))->filter('[data-venue-state="form"]'));
    }

    public function testAPlayerReplacedInEveryRoundReadsWhoPlaysAndAsksTheHost(): void
    {
        // The passcode from everybody (under Balanced a proven place asks none: OnlineVenueDoorPagesTest)
        OnlineVenueScene::door($this->messageBus, OnlineVenueScene::anyoneWithThePasscode());
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        // Signed in, the passcode is asked once - no promise of a single tap
        $form = $this->browser->request('GET', self::PAGE)->filter('[data-venue-form]');
        self::assertStringContainsString('Type the passcode and you are in.', $form->text());
        self::assertSame('Check in', trim($form->filter('[data-online-venue-form-target="label"]')->text()));
        $this->browser->request('POST', self::PAGE, $this->fields([]));
        self::assertStringStartsWith('/en/compete/', (string) $this->browser->getResponse()->headers->get('Location'));

        $participant = $this->database->fetchOne('SELECT id FROM competition_participant WHERE player_id = :player AND competition_id = :competition', ['player' => PlayerFixture::PLAYER_REGULAR, 'competition' => OnlineVenueScene::COMPETITION]);
        self::assertIsString($participant);
        $venueId = $this->database->fetchOne('SELECT id FROM online_venue');
        self::assertIsString($venueId);
        // The fixture's phone was ready already - a round like that stays with the original
        $this->database->executeStatement('DELETE FROM online_entry WHERE entry_id IN (SELECT id FROM competition_participant_round WHERE participant_id = :id)', ['id' => $participant]);
        $requestId = Uuid::uuid7()->toString();
        $name = $this->database->fetchOne('SELECT name FROM competition_participant WHERE id = :id', ['id' => $participant]);
        self::assertIsString($name);
        $this->messageBus->dispatch(new CheckInToVenue($requestId, $venueId, OnlineVenueScene::COMPETITION, OnlineVenueScene::PASSCODE, null, 'Sam Stand-in', $name, OnlineToken::generate()));
        $this->messageBus->dispatch(new AnswerVenueCheckInRequest(OnlineVenueScene::COMPETITION, $requestId, PlayerFixture::PLAYER_WITH_STRIPE, true, $participant, roundIds: [OnlineVenueScene::SOLO]));

        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(0, $crawler->filter('[data-venue-state="welcome_back"]'));
        self::assertCount(1, $crawler->filter('[data-venue-form]'));
        self::assertStringContainsString('Playing instead of you at', $crawler->filter('[data-venue-replaced]')->text());
        self::assertStringContainsString(': Sam Stand-in', $crawler->filter('[data-venue-replaced]')->text());
        self::assertStringNotContainsString('you are in', $crawler->filter('[data-venue-form]')->text());

        // A substitute who keeps their profile private is not named
        $this->database->executeStatement('UPDATE competition_participant SET player_id = :private WHERE name = :name', ['private' => PlayerFixture::PLAYER_PRIVATE, 'name' => 'Sam Stand-in']);
        $masked = $this->browser->request('GET', self::PAGE)->filter('[data-venue-replaced]')->text();
        self::assertStringContainsString('Somebody else is playing instead of you at', $masked);
        self::assertStringNotContainsString('Sam', $masked);

        // ... nor one the player blocked
        $this->database->executeStatement('UPDATE competition_participant SET player_id = :blocked WHERE name = :name', ['blocked' => PlayerFixture::PLAYER_WITH_FAVORITES, 'name' => 'Sam Stand-in']);
        self::assertStringContainsString(': Sam Stand-in', $this->browser->request('GET', self::PAGE)->filter('[data-venue-replaced]')->text());
        EventPhotoSeeding::block($this->database, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertStringNotContainsString('Sam', $this->browser->request('GET', self::PAGE)->filter('[data-venue-replaced]')->text());

        // Their tap asks the host, it no longer leads to a page without a round; the yes gives them one
        $this->browser->request('POST', self::PAGE, $this->fields([]));
        self::assertStringEndsWith(self::PAGE, (string) $this->browser->getResponse()->headers->get('Location'));
        $waiting = $this->database->fetchOne("SELECT id FROM online_check_in_request WHERE status = 'pending'");
        self::assertIsString($waiting);
        $this->messageBus->dispatch(new AnswerVenueCheckInRequest(OnlineVenueScene::COMPETITION, $waiting, PlayerFixture::PLAYER_WITH_STRIPE, true, $participant));
        self::assertSame([OnlineVenueScene::SOLO], $this->database->fetchFirstColumn('SELECT round_id FROM competition_participant_round WHERE participant_id = :id', ['id' => $participant]));
        $this->browser->request('GET', self::PAGE);
        self::assertStringStartsWith('/en/compete/', (string) $this->browser->getResponse()->headers->get('Location'));
    }

    public function testAGuestOfAnEarlierEventChecksInToTheNextOne(): void
    {
        $this->keepCookie(OnlineVenueCookie::NAME, OnlineRoundsFixture::TOKEN_ANONYMOUS);
        $tonight = $this->addOnlineEvent('Riverbend Night Two', 120);

        // Both are on: their own page first, the other event a small link away
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-venue-state="welcome_back"]'));
        $link = $crawler->filter('[data-venue-other-event] a')->attr('href');
        self::assertSame(self::PAGE . '?event=' . $tonight, $link);
        $crawler = $this->browser->request('GET', (string) $link);
        self::assertCount(1, $crawler->filter('input[name="passcode"]'));
        self::assertSame($tonight, $crawler->filter('input[name="event"]')->attr('value'));

        // Theirs is over: the form of the other one at once, their earlier page a small link under "Other options"
        OnlineVenueScene::start($this->database, OnlineVenueScene::SOLO, '3 hours');
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-venue-state="form"]'));
        self::assertSame($tonight, $crawler->filter('input[name="event"]')->attr('value'));
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS, $crawler->filter('[data-venue-more] [data-venue-earlier] a')->attr('href'));

        // No longer in the venue's window at all: the same
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '3 days', stopwatch_started_at = " . TestClock::SQL_NOW . " - INTERVAL '3 days' WHERE id = :id", ['id' => OnlineVenueScene::SOLO]);
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertSame($tonight, $crawler->filter('input[name="event"]')->attr('value'));
        self::assertCount(1, $crawler->filter('[data-venue-earlier] a'));
    }

    public function testACookieOfARowLinkedToAnAccountSinceIsDropped(): void
    {
        $this->keepCookie(OnlineVenueCookie::NAME, OnlineRoundsFixture::TOKEN_CONNECTED);
        $crawler = $this->browser->request('GET', self::PAGE);

        self::assertCount(1, $crawler->filter('[data-venue-state="form"]'));
        self::assertCount(0, $crawler->filter('[data-venue-earlier]'));
        self::assertStringNotContainsString(OnlineRoundsFixture::TOKEN_CONNECTED, (string) $this->browser->getResponse()->getContent());
        $cookie = $this->responseCookie(OnlineVenueCookie::NAME, self::PAGE);
        self::assertNotNull($cookie);
        self::assertTrue($cookie->isCleared());
    }

    public function testSigningInWhileWaitingOffersOneTapAndTakesTheGuestsCheckInBack(): void
    {
        // The passcode from everybody: a wrong one is part of the story (under Balanced Olivia's account asks none)
        OnlineVenueScene::door($this->messageBus, OnlineVenueScene::anyoneWithThePasscode());
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Olivia Online']));
        $wait = $this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE);
        self::assertNotNull($wait);
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());

        // Olivia's own account
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(0, $crawler->filter('[data-venue-state="waiting"]'));
        self::assertCount(1, $crawler->filter('[data-venue-you]'));

        // A wrong passcode leaves the guest's check-in waiting
        $this->browser->request('POST', self::PAGE, ['_token' => 'csrf-token', 'action' => 'check_in', 'passcode' => 'wrong']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('pending', $this->database->fetchOne('SELECT status FROM online_check_in_request WHERE wait_token = :token', ['token' => $wait->getValue()]));

        $this->browser->request('POST', self::PAGE, ['_token' => 'csrf-token', 'action' => 'check_in', 'passcode' => OnlineVenueScene::PASSCODE]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED, $this->browser->getResponse()->headers->get('Location'));
        self::assertSame('withdrawn', $this->database->fetchOne('SELECT status FROM online_check_in_request WHERE wait_token = :token', ['token' => $wait->getValue()]));
        self::assertTrue($this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE)?->isCleared());
    }

    public function testAPlayersYesGoesToNobodyElseOnTheSameComputer(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('POST', self::PAGE, ['_token' => 'csrf-token', 'action' => 'check_in', 'passcode' => OnlineVenueScene::PASSCODE]);
        self::assertResponseStatusCodeSame(303);
        $wait = $this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE);
        self::assertNotNull($wait);
        $requestId = $this->database->fetchOne('SELECT id FROM online_check_in_request WHERE wait_token = :token', ['token' => $wait->getValue()]);
        self::assertIsString($requestId);
        $this->messageBus->dispatch(new AnswerVenueCheckInRequest(OnlineVenueScene::COMPETITION, $requestId, PlayerFixture::PLAYER_WITH_STRIPE, true, null));

        // Signed out, and then somebody else signed in (no host - a host gets the host card): the form, nobody's link -
        // and "Start over" touches nothing
        foreach ([null, PlayerFixture::PLAYER_PRIVATE] as $somebodyElse) {
            $this->browser->getCookieJar()->clear();

            if ($somebodyElse !== null) {
                TestingLogin::asPlayer($this->browser, $somebodyElse);
            }

            $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());
            $crawler = $this->browser->request('GET', self::PAGE);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('input[name="passcode"]'));
            // The secret stays for the one it belongs to
            self::assertNull($this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE));
        }

        $this->browser->getCookieJar()->clear();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());
        $this->browser->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame(303);
        self::assertStringStartsWith('/en/compete/', (string) $this->browser->getResponse()->headers->get('Location'));
    }

    public function testADraftEventIsNeverNamedNorCheckedInTo(): void
    {
        $this->database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => OnlineVenueScene::COMPETITION]);

        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-venue-state="nothing_now"]'));
        self::assertStringNotContainsString('Online Test Cup', (string) $this->browser->getResponse()->getContent());
    }

    public function testTheResultsLinkLeadsToTheLatestPublicOnlineResults(): void
    {
        $crawler = $this->browser->request('GET', '/play/' . OnlineVenueScene::SLUG . '/results', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-venue-state="no_results"]'));

        $this->database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OnlineVenueScene::SOLO]);
        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 3000 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);

        $this->browser->request('GET', '/play/' . OnlineVenueScene::SLUG . '/results', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseStatusCodeSame(302);
        self::assertSame('/en/events/online-test-cup/results/online-round', $this->browser->getResponse()->headers->get('Location'));

        // Never to a draft's
        $this->database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => OnlineVenueScene::COMPETITION]);
        $this->browser->request('GET', '/play/' . OnlineVenueScene::SLUG . '/results', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private function fields(array $fields): array
    {
        return $fields + [
            '_token' => 'csrf-token',
            'action' => 'check_in',
            'passcode' => OnlineVenueScene::PASSCODE,
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN,
        ];
    }

    private function addOnlineEvent(string $name, int $startsInMinutes): string
    {
        $competitionId = Uuid::uuid7()->toString();
        $roundId = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            'INSERT INTO competition (id, name, slug, is_online, approved_at, created_at, organization_id) VALUES (:id, :name, :slug, true, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ', :organization)',
            ['id' => $competitionId, 'name' => $name, 'slug' => 'venue-' . substr($competitionId, -8), 'organization' => OnlineVenueScene::ORGANIZATION],
        );
        $this->database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) VALUES (:id, :competition, 'Round', 60, " . TestClock::SQL_NOW . " + INTERVAL '{$startsInMinutes} minutes', 'round', 'solo')",
            ['id' => $roundId, 'competition' => $competitionId],
        );
        $this->messageBus->dispatch(new EnableOnlineRound($competitionId, $roundId, PlayerFixture::PLAYER_ADMIN));

        return $competitionId;
    }

    private function checkIns(): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM online_check_in_request');
        self::assertTrue(is_int($count) || is_string($count));

        return (int) $count;
    }

    private function responseCookie(string $name, string $path): null|ResponseCookie
    {
        foreach ($this->browser->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name && $cookie->getPath() === $path) {
                return $cookie;
            }
        }

        return null;
    }

    /**
     * Without its expiry: it counts from the test's fixed clock, while the test browser drops cookies by the real one
     */
    private function keepCookie(string $name, string $value): void
    {
        $this->browser->getCookieJar()->set(new Cookie($name, $value, null, self::PAGE, 'localhost', true, true));
    }
}
