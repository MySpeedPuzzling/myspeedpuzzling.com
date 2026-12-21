<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineVenue;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ChangeEventVenueDoor;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\RenewOnlineVenueDoorKey;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueAttempts;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoorKeys;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Cookie as ResponseCookie;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The venue page's door (docs/features/online-competitions/venue.md §3 "As built: the door"): a signed-in player with
 * a proven place gets one "Puzzle as <name>" without a passcode; the QR code's key is taken off the address at once
 * (a cookie with the venue's paths only, a redirect to the clean address, no Referer) and skips the passcode; an old
 * key reads like a wrong passcode; a returning guest's device is remembered; a guest who typed the address types the
 * passcode; Most secure turns guests away; Most convenient lets a new name in. HTTPS on: the cookies are Secure.
 */
final class OnlineVenueDoorPagesTest extends WebTestCase
{
    private const string PAGE = '/en/play/' . OnlineVenueScene::SLUG;
    private const array VENUE_PATHS = ['/de/play/riverbend', '/en/play/riverbend', '/es/play/riverbend', '/fr/play/riverbend', '/hrat/riverbend', '/ja/play/riverbend'];

    private KernelBrowser $browser;
    private Connection $database;
    private MessageBusInterface $messageBus;
    private string $venueId;

    protected function setUp(): void
    {
        TurnstileHttpMock::reset();
        $this->browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);
        $this->database = self::getContainer()->get(Connection::class);
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->venueId = OnlineVenueScene::build($this->database, $this->messageBus);
    }

    public function testASignedInPlayerWithAProvenPlacePuzzlesWithOneTap(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        self::assertCount(0, $crawler->filter('[data-venue-sign-in-first]'));
        self::assertNotNull($crawler->filter('[data-venue-passcode]')->attr('hidden'));
        self::assertNotNull($crawler->filter('input[name="passcode"]')->attr('disabled'));
        self::assertStringStartsWith('Puzzle as ', trim($crawler->filter('[data-online-venue-form-target="label"]')->text()));
        self::assertCount(0, $crawler->filter('[data-venue-you]'));

        $this->browser->request('POST', self::PAGE, ['_token' => 'csrf-token', 'action' => 'check_in']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED, $this->browser->getResponse()->headers->get('Location'));
        // An account is its own memory: no device cookie
        self::assertNull($this->responseCookie(OnlineVenueCookie::KNOWN_NAME, self::PAGE));
    }

    public function testAGuestWhoTypedTheAddressSeesSignInFirstAndTypesThePasscode(): void
    {
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('[data-venue-sign-in-first] [data-venue-sign-in]'));
        self::assertCount(1, $crawler->filter('[data-venue-or-guest]'));
        self::assertNull($crawler->filter('[data-venue-passcode]')->attr('hidden'));
        self::assertNotNull($crawler->filter('input[name="passcode"]')->attr('required'));
        self::assertCount(0, $crawler->filter('[data-venue-door-proof]'));
        // No guest sees the list's names
        $page = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('Arthur Anonymous', $page);
        self::assertStringNotContainsString('Nora Notoken', $page);

        // Without the passcode: the door's one 422
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '']));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-venue-error="passcode"]'));
    }

    public function testTheQrCodesKeyLeavesTheAddressAtOnceAndSkipsThePasscode(): void
    {
        $key = $this->doorKey();

        // The address without a language and the page itself: both take the key off at once
        $this->browser->request('GET', '/play/' . OnlineVenueScene::SLUG . '?k=' . $key, server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseStatusCodeSame(302);
        self::assertStringNotContainsString($key, (string) $this->browser->getResponse()->headers->get('Location'));
        $this->browser->request('GET', self::PAGE . '?event=' . OnlineVenueScene::COMPETITION . '&k=' . $key);
        self::assertResponseStatusCodeSame(302);
        $response = $this->browser->getResponse();
        self::assertSame(self::PAGE . '?event=' . OnlineVenueScene::COMPETITION, $response->headers->get('Location'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertStringNotContainsString($key, (string) $response->getContent());

        $cookies = array_values(array_filter($response->headers->getCookies(), static fn (ResponseCookie $one): bool => $one->getName() === OnlineVenueCookie::KEY_NAME));
        $paths = array_map(static fn (ResponseCookie $one): string => $one->getPath(), $cookies);
        sort($paths);
        self::assertSame(self::VENUE_PATHS, $paths);

        foreach ($cookies as $cookie) {
            self::assertSame($key, $cookie->getValue());
            self::assertTrue($cookie->isSecure());
            self::assertTrue($cookie->isHttpOnly());
            self::assertSame('lax', $cookie->getSameSite());
            self::assertLessThanOrEqual(OnlineVenueCookie::KEY_LIFETIME_SECONDS, $cookie->getMaxAge());
        }

        // A made-up key is no cookie
        $this->browser->request('GET', self::PAGE . '?k=not-a-key');
        self::assertResponseStatusCodeSame(302);
        self::assertNull($this->responseCookie(OnlineVenueCookie::KEY_NAME, self::PAGE));

        // With it: no passcode, then the name
        $this->keepCookie(OnlineVenueCookie::KEY_NAME, $key);
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-venue-door-proof="qr"]'));
        self::assertNotNull($crawler->filter('[data-venue-passcode]')->attr('hidden'));
        self::assertCount(1, $crawler->filter('input[name="name"]'));
        // The key replaces the passcode, never the robot check
        self::assertCount(1, $crawler->filter('[data-turnstile-target="widget"]'));
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '', 'cf-turnstile-response' => '']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->checkIns());

        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '']));
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->browser->getResponse()->headers->get('Location'));
        self::assertSame('qr', $this->database->fetchOne("SELECT via FROM online_check_in_request WHERE status = 'admitted'"));
        // Used once: forgotten; the device is remembered now (Balanced), with the same flags
        self::assertTrue($this->responseCookie(OnlineVenueCookie::KEY_NAME, self::PAGE)?->isCleared());
        $known = $this->responseCookie(OnlineVenueCookie::KNOWN_NAME, self::PAGE);
        self::assertNotNull($known);
        self::assertTrue($known->isSecure() && $known->isHttpOnly());
        self::assertSame('lax', $known->getSameSite());
        self::assertStringNotContainsString(OnlineRoundsFixture::TOKEN_ANONYMOUS, (string) $known->getValue());
    }

    public function testAnOldQrCodeReadsLikeAWrongPasscode(): void
    {
        $this->keepCookie(OnlineVenueCookie::KEY_NAME, $this->doorKey());
        $this->messageBus->dispatch(new RenewOnlineVenueDoorKey(OnlineVenueScene::ORGANIZATION));

        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(0, $crawler->filter('[data-venue-door-proof]'));
        self::assertNull($crawler->filter('[data-venue-passcode]')->attr('hidden'));

        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '']));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This QR code no longer opens the door', $this->browser->getCrawler()->filter('[data-venue-error="passcode"]')->text());
        self::assertTrue($this->responseCookie(OnlineVenueCookie::KEY_NAME, self::PAGE)?->isCleared());
        self::assertSame(0, $this->checkIns());
    }

    public function testAReturningGuestIsWelcomedBackWithoutThePasscode(): void
    {
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous']));
        self::assertResponseStatusCodeSame(303);
        $known = $this->responseCookie(OnlineVenueCookie::KNOWN_NAME, self::PAGE);
        self::assertNotNull($known);

        // Another day, the coming-back cookie gone: the device alone
        $this->browser->getCookieJar()->clear();
        $this->database->executeStatement('UPDATE competition_participant SET checked_in_at = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $this->keepCookie(OnlineVenueCookie::KNOWN_NAME, (string) $known->getValue());
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Welcome back, Arthur Anonymous', $crawler->filter('[data-venue-remembered]')->text());
        self::assertSame('Arthur Anonymous', $crawler->filter('input[name="name"]')->attr('value'));
        self::assertNotNull($crawler->filter('[data-venue-passcode]')->attr('hidden'));
        self::assertCount(1, $crawler->filter('[data-venue-forget-device]'));

        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '']));
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->browser->getResponse()->headers->get('Location'));

        // "Not you?" lets go of the device
        $this->browser->request('POST', self::PAGE, ['act' => 'forget']);
        self::assertResponseStatusCodeSame(303);
        self::assertTrue($this->responseCookie(OnlineVenueCookie::KNOWN_NAME, self::PAGE)?->isCleared());

        // A forged or another venue's value is nobody
        $this->browser->getCookieJar()->clear();
        $this->keepCookie(OnlineVenueCookie::KNOWN_NAME, substr((string) $known->getValue(), 0, -1) . '0');
        self::assertCount(0, $this->browser->request('GET', self::PAGE)->filter('[data-venue-remembered]'));
    }

    public function testMostSecureTurnsAGuestAway(): void
    {
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostSecure());

        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('This competition is for MySpeedPuzzling accounts', $crawler->filter('[data-venue-sign-in-first]')->text());
        self::assertCount(0, $crawler->filter('[data-venue-form]'));
        self::assertCount(0, $crawler->filter('[data-venue-or-guest]'));

        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->checkIns());

        // Signed in: everybody types the passcode
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertNull($crawler->filter('[data-venue-passcode]')->attr('hidden'));
        self::assertCount(1, $crawler->filter('[data-venue-you]'));
    }

    public function testMostConvenientLetsANewNameIn(): void
    {
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostConvenient());
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));

        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertNotNull($crawler->filter('[data-venue-passcode]')->attr('hidden'));

        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Rowan Newcomer', 'passcode' => '']));
        self::assertResponseStatusCodeSame(303);
        self::assertStringStartsWith('/en/compete/', (string) $this->browser->getResponse()->headers->get('Location'));
        self::assertSame('open', $this->database->fetchOne("SELECT via FROM online_check_in_request WHERE typed_name = 'Rowan Newcomer'"));
    }

    public function testTheTeamSetsTheDoorAndAnEventMayHaveItsOwn(): void
    {
        $settings = '/en/organization-online-venue/' . OnlineVenueScene::ORGANIZATION;
        $eventDoor = '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/door';

        // Somebody outside the team sees neither
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', $eventDoor);
        self::assertResponseStatusCodeSame(403);
        $this->browser->request('GET', '/en/organization-online-venue/' . OnlineVenueScene::ORGANIZATION . '/qr.svg?door=1');
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $this->browser->request('GET', $settings);
        self::assertResponseIsSuccessful();
        self::assertSame('balanced', $crawler->filter('[data-venue-door-card] input[name="door[preset]"][checked]')->attr('value'));
        self::assertStringContainsString('?k=' . $this->doorKey(), $crawler->filter('[data-venue-door-qr]')->html());
        self::assertCount(1, $crawler->filter('[data-venue-new-qr]'));
        self::assertCount(1, $crawler->filter('[data-venue-forget-devices]'));

        // The door QR: a download of its own, never cached
        $this->browser->request('GET', '/en/organization-online-venue/' . OnlineVenueScene::ORGANIZATION . '/qr.svg?door=1');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('play-riverbend-door.svg', (string) $this->browser->getResponse()->headers->get('Content-Disposition'));
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));

        // "Make a new QR code" and "Forget all devices"
        $old = $this->doorKey();
        $this->browser->request('POST', $settings, ['_token' => 'csrf-token', 'action' => 'new_qr']);
        self::assertResponseStatusCodeSame(303);
        self::assertNotSame($old, $this->doorKey());
        $this->browser->request('POST', $settings, ['_token' => 'csrf-token', 'action' => 'forget_devices']);
        self::assertResponseStatusCodeSame(303);
        self::assertNotNull($this->database->fetchOne('SELECT devices_forgotten_at FROM online_venue WHERE id = :id', ['id' => $this->venueId]));

        // A custom door: no QR code that stands for the passcode then
        $this->browser->request('POST', $settings, ['_token' => 'csrf-token', 'action' => 'door', 'door' => ['preset' => 'custom', 'who' => 'list', 'passcode' => 'everyone', 'qr' => '1', 'remember' => '1']]);
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->browser->request('GET', $settings);
        self::assertSame('custom', $crawler->filter('[data-venue-door-card] input[name="door[preset]"][checked]')->attr('value'));
        self::assertCount(0, $crawler->filter('[data-venue-door-qr]'));
        $this->browser->request('GET', '/en/organization-online-venue/' . OnlineVenueScene::ORGANIZATION . '/qr.svg?door=1');
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('POST', $settings, ['_token' => 'csrf-token', 'action' => 'door', 'door' => ['preset' => 'balanced']]);

        // The event's own door, and back to the venue's
        $crawler = $this->browser->request('GET', $eventDoor);
        self::assertResponseIsSuccessful();
        self::assertSame('venue', $crawler->filter('input[name="door[preset]"][checked]')->attr('value'));
        $this->browser->request('POST', $eventDoor, ['_token' => 'csrf-token', 'door' => ['preset' => 'secure']]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/links', $this->browser->getResponse()->headers->get('Location'));
        self::assertNotNull($this->database->fetchOne('SELECT online_door FROM competition WHERE id = :id', ['id' => OnlineVenueScene::COMPETITION]));
        $crawler = $this->browser->request('GET', '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance');
        self::assertStringContainsString('Most secure', $crawler->filter('[data-venue-door-line]')->text());

        $this->browser->request('POST', $eventDoor, ['_token' => 'csrf-token', 'door' => ['preset' => 'venue']]);
        self::assertResponseStatusCodeSame(303);
        self::assertNull($this->database->fetchOne('SELECT online_door FROM competition WHERE id = :id', ['id' => OnlineVenueScene::COMPETITION]));
    }

    public function testAClosedVenueSaysSoToEveryoneTheDoorAsksNoPasscode(): void
    {
        // Not open yet: the QR code was printed after closing (closing makes a new key), people scan it before a host taps Open
        $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, false));
        $closedKey = $this->doorKey();

        // A guest holding the current key: the door's own words, visible, and the key stays
        $this->keepCookie(OnlineVenueCookie::KEY_NAME, $closedKey);
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '']));
        self::assertResponseStatusCodeSame(422);
        $this->assertVisibleDoorError();
        self::assertStringNotContainsString('no longer opens', $this->browser->getCrawler()->filter('[data-venue-error="passcode"]')->text());
        self::assertNull($this->responseCookie(OnlineVenueCookie::KEY_NAME, self::PAGE), 'a key the door still takes is kept');

        // A signed-in player with a proven place (Balanced asks them no passcode)
        $this->browser->getCookieJar()->clear();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('POST', self::PAGE, ['_token' => 'csrf-token', 'action' => 'check_in']);
        self::assertResponseStatusCodeSame(422);
        $this->assertVisibleDoorError();

        // Most convenient: nobody types a passcode
        $this->browser->getCookieJar()->clear();
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostConvenient());
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Rowan Newcomer', 'passcode' => '']));
        self::assertResponseStatusCodeSame(422);
        $this->assertVisibleDoorError();
        self::assertSame(0, $this->checkIns());
    }

    public function testAWrongDoorKeyCountsInTheLimitsOfWrongPasscodes(): void
    {
        $wrong = self::getContainer()->get('limiter.online_venue_wrong')->create(OnlineVenueAttempts::addressOf('127.0.0.1'));
        $left = $wrong->consume(0)->getRemainingTokens();

        $this->keepCookie(OnlineVenueCookie::KEY_NAME, OnlineToken::generate());
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame($left - 1, $wrong->consume(0)->getRemainingTokens());

        // The last ones used up: even the current key waits, as after wrong passcodes
        $wrong->consume($left - 1);
        $this->keepCookie(OnlineVenueCookie::KEY_NAME, $this->doorKey());
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '']));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-venue-error="form"]'));
        self::assertSame(0, $this->checkIns());
    }

    public function testADoubleTapWithTheQrCodeIsOneCheckIn(): void
    {
        $key = $this->doorKey();
        $this->keepCookie(OnlineVenueCookie::KEY_NAME, $key);
        $formKey = OnlineToken::generate();

        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '', 'form_key' => $formKey]));
        self::assertResponseStatusCodeSame(303);
        $first = $this->browser->getResponse()->headers->get('Location');

        // The second tap left before the first answer came: it still carries the key, not yet the remembered device
        $this->browser->getCookieJar()->clear();
        $this->keepCookie(OnlineVenueCookie::KEY_NAME, $key);
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '', 'form_key' => $formKey]));
        self::assertResponseStatusCodeSame(303);
        self::assertSame($first, $this->browser->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->checkIns());
    }

    public function testAttendanceSaysHowEachPersonCameIn(): void
    {
        // Arthur by the QR code, Olivia by her personal link (no door), Nora from before the door's switches
        $this->keepCookie(OnlineVenueCookie::KEY_NAME, $this->doorKey());
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '']));
        self::assertResponseStatusCodeSame(303);
        $this->database->executeStatement('UPDATE competition_participant SET checked_in_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $this->browser->getCookieJar()->clear();
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Nora Notoken']));
        self::assertResponseStatusCodeSame(303);
        $this->database->executeStatement("UPDATE online_check_in_request SET via = NULL WHERE typed_name = 'Nora Notoken'");

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $this->browser->request('GET', '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance');
        self::assertResponseIsSuccessful();
        $via = static fn (string $participantId): null|string => $crawler->filter('[data-venue-person="' . $participantId . '"] [data-venue-came-via]')->count() > 0
            ? $crawler->filter('[data-venue-person="' . $participantId . '"] [data-venue-came-via]')->attr('data-venue-came-via')
            : null;

        self::assertSame('qr', $via(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS));
        self::assertSame('personal_link', $via(OnlineRoundsFixture::PARTICIPANT_CONNECTED));
        self::assertNull($via(OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN), 'a check-in from before the switches says nothing');
        self::assertStringContainsString('venue QR code', $crawler->filter('[data-venue-person="' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS . '"] [data-venue-came-via]')->text());
    }

    public function testAnEventsOwnDoorGetsTheQrCodeWhenTheVenuesDoesNot(): void
    {
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostSecure());
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $settings = '/en/organization-online-venue/' . OnlineVenueScene::ORGANIZATION;

        self::assertCount(0, $this->browser->request('GET', $settings)->filter('[data-venue-door-qr]'));
        $this->browser->request('GET', $settings . '/qr.svg?door=1');
        self::assertResponseStatusCodeSame(404);

        $this->messageBus->dispatch(new ChangeEventVenueDoor(OnlineVenueScene::COMPETITION, VenueDoorPolicy::balanced()));
        self::assertStringContainsString('?k=' . $this->doorKey(), $this->browser->request('GET', $settings)->filter('[data-venue-door-qr]')->html());
        $this->browser->request('GET', $settings . '/qr.svg?door=1');
        self::assertResponseIsSuccessful();
    }

    private function assertVisibleDoorError(): void
    {
        $error = $this->browser->getCrawler()->filter('[data-venue-error="passcode"]');
        self::assertCount(1, $error, 'the door\'s refusal is said once');
        self::assertCount(0, $error->ancestors()->reduce(static fn (Crawler $ancestor): bool => $ancestor->attr('hidden') !== null), 'never inside a hidden field');
        self::assertStringContainsString('passcode', strtolower($error->text()));
    }

    private function checkIns(): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM online_check_in_request');
        self::assertTrue(is_int($count) || is_string($count));

        return (int) $count;
    }

    private function doorKey(): string
    {
        $venue = self::getContainer()->get(OnlineVenueRepository::class)->get($this->venueId);

        return self::getContainer()->get(VenueDoorKeys::class)->keyOf($venue);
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

    private function responseCookie(string $name, string $path): null|ResponseCookie
    {
        foreach ($this->browser->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name && $cookie->getPath() === $path) {
                return $cookie;
            }
        }

        return null;
    }

    private function keepCookie(string $name, string $value): void
    {
        $this->browser->getCookieJar()->set(new Cookie($name, $value, null, self::PAGE, 'localhost', true, true));
    }
}
