<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineVenue;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\ParticipantRegisteredWithoutAccount;
use SpeedPuzzling\Web\Message\ChangeEventVenueDoor;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\ClaimParticipantByToken;
use SpeedPuzzling\Web\Message\ConnectCompetitionParticipant;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\RenewOnlineVenueDoorKey;
use SpeedPuzzling\Web\MessageHandler\CheckInToVenueHandler;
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
use SpeedPuzzling\Web\Value\VenueDoorPasscode;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorWho;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Cookie as ResponseCookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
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
        self::assertCount(0, $crawler->filter('[data-venue-passcode], input[name="passcode"]'), 'Not asked: not on the page at all');
        self::assertStringStartsWith('Puzzle as ', trim($crawler->filter('[data-online-venue-form-target="label"]')->text()));
        self::assertCount(0, $crawler->filter('[data-venue-you]'));

        $this->browser->request('POST', self::PAGE, ['_token' => 'csrf-token', 'action' => 'check_in']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED, $this->browser->getResponse()->headers->get('Location'));
        // An account is its own memory: no device cookie
        self::assertNull($this->responseCookie(OnlineVenueCookie::KNOWN_NAME, self::PAGE));
    }

    /**
     * Signed in, linked to nobody here, a free name like theirs on the list (Balanced: signed-in people pick their name or
     * join - OnlineVenueSignedInDoorTest has the rules): "Is this you?" with one solid "Yes, I'm …", a quiet "None of
     * these", each answer a token - never the place's id - and the yes is the check-in
     */
    public function testASignedInPlayerLikeAFreeNameIsAskedIsThisYou(): void
    {
        // Nobody of the event's team: the door asks them the passcode
        $this->database->executeStatement("UPDATE player SET name = 'Arthur Anonymous' WHERE id = :id", ['id' => PlayerFixture::PLAYER_PRIVATE]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        $this->browser->request('GET', self::PAGE);

        $crawler = $this->browser->request('POST', self::PAGE, $this->fields([]));
        self::assertResponseStatusCodeSame(422);
        $step = $crawler->filter('[data-venue-match-step]');
        self::assertCount(1, $step);
        self::assertSame('Is this you?', trim($step->filter('h2')->text()));
        // A puzzler's screen says "the host" (one name here; several = "these names")
        self::assertSame('The host has this name on the list.', trim($step->filter('[data-venue-match-help]')->text()));
        $yes = $step->filter('button[data-venue-match]');
        self::assertCount(1, $yes);
        self::assertSame("Yes, I'm Arthur Anonymous", trim($yes->filter('[data-venue-busy-label]')->text()));
        self::assertStringContainsString('btn-primary', (string) $yes->attr('class'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{24}$/', (string) $yes->attr('value'));
        self::assertSame("None of these, I'm new", trim($step->filter('button[data-venue-match-new] [data-venue-busy-label]')->text()));
        self::assertStringNotContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, (string) $this->browser->getResponse()->getContent());
        // The answered step travels along out of sight, and so does everything but the question
        self::assertNotNull($crawler->filter('[data-venue-step="check-in"]')->attr('hidden'));
        self::assertNotNull($crawler->filter('[data-venue-more]')->attr('hidden'));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*)::int FROM online_check_in_request'));

        // The page's own form, through its own button: the form key, the event, the kept passcode go along as rendered
        self::assertSame(OnlineVenueScene::PASSCODE, $crawler->filter('input[name="passcode"]')->attr('value'));
        $this->browser->submit($yes->form());
        self::assertResponseStatusCodeSame(303);
        self::assertStringStartsWith('/en/compete/', (string) $this->browser->getResponse()->headers->get('Location'));
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]));
    }

    public function testAGuestWhoTypedTheAddressSeesSignInFirstAndTypesThePasscode(): void
    {
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('[data-venue-sign-in-first] [data-venue-sign-in]'));
        // One solid button on a Balanced door (Jan, 2026-12-22): "Sign in with MySpeedPuzzling"; the guest's way is an
        // outline button over a folded form - its link the same form open, for a browser without the script
        $solid = $crawler->filter('[data-venue-frame] .btn-primary')->reduce(static fn (Crawler $button): bool => $button->closest('[hidden]') === null);
        self::assertSame(['Sign in with MySpeedPuzzling'], $solid->each(static fn (Crawler $button): string => trim($button->text())));
        $guest = $crawler->filter('[data-venue-sign-in-first] [data-venue-guest-open]');
        self::assertSame('Check in as a guest', trim($guest->text()));
        self::assertStringContainsString('btn-outline-primary', (string) $guest->attr('class'));
        self::assertCount(0, $crawler->filter('[data-venue-or-guest]'), 'The button says it');
        self::assertNotNull($crawler->filter('[data-venue-guest-form]')->attr('hidden'));
        self::assertCount(1, $crawler->filter('[data-venue-sign-in-first] [data-venue-event]'), 'Which event it is stands above the folded form');
        self::assertCount(0, $crawler->filter('[data-venue-guest-form] [data-venue-event]'), 'Said once');
        // The robot check starts with the form, never under a hidden one
        self::assertStringNotContainsString('turnstile', (string) $crawler->filter('form[data-venue-form]')->attr('data-controller'));
        self::assertCount(1, $crawler->filter('[data-venue-more]')->reduce(static fn (Crawler $more): bool => $more->closest('[hidden]') === null), 'Other options stay in reach while folded');
        // No guest sees the list's names
        $page = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('Arthur Anonymous', $page);
        self::assertStringNotContainsString('Nora Notoken', $page);

        // The button's link: the same form, open
        $crawler = $this->browser->request('GET', (string) $guest->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertNull($crawler->filter('[data-venue-guest-form]')->attr('hidden'));
        self::assertCount(0, $crawler->filter('[data-venue-guest-open]'));
        self::assertCount(1, $crawler->filter('[data-venue-or-guest]'));
        // The form open: its own button is the one solid button, signing in the outline one
        $solidOpen = $crawler->filter('[data-venue-frame] .btn-primary')->reduce(static fn (Crawler $button): bool => $button->closest('[hidden]') === null);
        self::assertSame([], array_filter($solidOpen->each(static fn (Crawler $button): string => trim($button->text())), static fn (string $text): bool => $text === 'Sign in with MySpeedPuzzling'));
        self::assertStringContainsString('btn-outline-primary', (string) $crawler->filter('[data-venue-sign-in]')->attr('class'));
        self::assertNull($crawler->filter('[data-venue-passcode]')->attr('hidden'));
        self::assertNotNull($crawler->filter('input[name="passcode"]')->attr('required'));
        self::assertCount(0, $crawler->filter('[data-venue-door-proof]'));
        parse_str((string) parse_url((string) $crawler->filter('[data-venue-sign-in]')->attr('href'), PHP_URL_QUERY), $login);
        self::assertSame(self::PAGE . '?form=1', $login['return'] ?? null, 'Signing in leads back to the form');

        // Without the passcode: the door's one 422
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '']));
        self::assertResponseStatusCodeSame(422);
        $crawler = $this->browser->getCrawler();
        self::assertCount(1, $crawler->filter('[data-venue-error="passcode"]'));
        self::assertNull($crawler->filter('[data-venue-guest-form]')->attr('hidden'), 'An answer: the form stays open');

        // A wrong passcode is never sent back; one the door did not refuse stays (a lost robot check, a missing name)
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => 'Wrong 1']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('', $this->browser->getCrawler()->filter('input[name="passcode"]')->attr('value'));
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => '']));
        self::assertResponseStatusCodeSame(422);
        $crawler = $this->browser->getCrawler();
        self::assertCount(0, $crawler->filter('[data-venue-error="passcode"]'));
        self::assertSame(OnlineVenueScene::PASSCODE, $crawler->filter('input[name="passcode"]')->attr('value'));
        self::assertStringNotContainsString(rawurlencode(OnlineVenueScene::PASSCODE), (string) $crawler->filter('[data-venue-sign-in]')->attr('href'), 'Never in an address');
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
        self::assertCount(0, $crawler->filter('[data-venue-passcode], input[name="passcode"]'), 'Not asked: not on the page at all');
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
        self::assertCount(0, $crawler->filter('[data-venue-passcode], input[name="passcode"]'), 'Not asked: not on the page at all');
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
        // (the last character changed for sure - a value already ending in '0' stayed valid: a flake one run in 16)
        $value = (string) $known->getValue();
        $this->keepCookie(OnlineVenueCookie::KNOWN_NAME, substr($value, 0, -1) . (str_ends_with($value, '0') ? '1' : '0'));
        self::assertCount(0, $this->browser->request('GET', self::PAGE)->filter('[data-venue-remembered]'));
    }

    /**
     * A name typed at the door opens the place of somebody who registered without an account (registration.md "Connecting
     * it to an account") - and signing in on it afterwards never makes the place this account's: only the link of their
     * own registration does, which the page names and never shows
     */
    public function testANameTypedAtTheDoorAndASignInAfterItConnectNobodyToARegistrationWithoutAnAccount(): void
    {
        $arthur = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
        $playerOf = fn (): mixed => $this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = ?', [$arthur]);
        $claimToken = 'DoorTestCLaimLink22222';
        $this->database->executeStatement('UPDATE competition_participant SET claim_token = ? WHERE id = ?', [$claimToken, $arthur]);
        $this->database->executeStatement(
            "INSERT INTO guest_registration (id, competition_id, participant_id, name, email, locale, round_ids, requested_at, confirmed_at)
             VALUES (?, ?, ?, 'Arthur Anonymous', 'arthur@example.com', 'en', '[]', " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            [Uuid::uuid7()->toString(), OnlineVenueScene::COMPETITION, $arthur],
        );

        // Signed out: walking in by the name works as for everybody
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous']));
        self::assertResponseStatusCodeSame(303);
        $page = (string) $this->browser->getResponse()->headers->get('Location');
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS, $page);

        // Signed in on it (nobody of the event's team): nothing for the page to connect, and nothing that would hand them the way
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        $crawler = $this->browser->request('GET', $page);
        self::assertResponseIsSuccessful();
        $connect = json_decode((string) $crawler->filter('[data-compete-connect-value]')->attr('data-compete-connect-value'), true);
        self::assertIsArray($connect);
        self::assertSame(['guest_registration', null], [$connect['status'] ?? null, $connect['url'] ?? null]);
        self::assertStringContainsString('open the link in your registration e-mail', $crawler->filter('p.compete-connect')->first()->text());
        self::assertStringNotContainsString($claimToken, (string) $this->browser->getResponse()->getContent());
        self::assertStringNotContainsString('/registration/', (string) $this->browser->getResponse()->getContent());

        // Asked for by hand, an organiser's "This is me" too
        foreach ([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN] as $player) {
            TestingLogin::asPlayer($this->browser, $player);
            $this->browser->request('POST', $page . '/connect', ['_token' => 'csrf-token', 'confirm' => '1']);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('"status":"guest_registration"', (string) $this->browser->getResponse()->getContent());
            self::assertNull($playerOf());
        }

        // And whoever would dispatch it without asking the rules
        try {
            $this->messageBus->dispatch(new ConnectCompetitionParticipant(OnlineVenueScene::COMPETITION, PlayerFixture::PLAYER_PRIVATE, $arthur));
            self::fail('A registration without an account was connected by its personal link');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(ParticipantRegisteredWithoutAccount::class, $e->getPrevious());
            self::assertNull($playerOf());
        }

        // The person themselves, by the link of their own registration - then this page is theirs as every connected one
        $this->messageBus->dispatch(new ClaimParticipantByToken(OnlineVenueScene::COMPETITION, $claimToken, PlayerFixture::PLAYER_PRIVATE));
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $playerOf());
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        $this->browser->request('POST', $page . '/connect', ['_token' => 'csrf-token']);
        self::assertStringContainsString('"status":"already_connected"', (string) $this->browser->getResponse()->getContent());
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
        self::assertCount(0, $crawler->filter('[data-venue-passcode], input[name="passcode"]'), 'Not asked: not on the page at all');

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
        // "Signed-in people not on my list" not sent and no preset like the rest: they wait for a host
        self::assertSame('wait', $crawler->filter('[data-venue-door-card] input[name="door[signed_in]"][checked]')->attr('value'));
        self::assertCount(0, $crawler->filter('[data-venue-door-qr]'));
        $this->browser->request('POST', $settings, ['_token' => 'csrf-token', 'action' => 'door', 'door' => ['preset' => 'custom', 'who' => 'list', 'passcode' => 'everyone', 'qr' => '1', 'remember' => '1', 'signed_in' => 'pick']]);
        self::assertSame('pick', $this->browser->request('GET', $settings)->filter('[data-venue-door-card] input[name="door[signed_in]"][checked]')->attr('value'));
        // A preset wins over a switch sent with it, as for the other five
        $this->browser->request('POST', $settings, ['_token' => 'csrf-token', 'action' => 'door', 'door' => ['preset' => 'secure', 'signed_in' => 'pick']]);
        $crawler = $this->browser->request('GET', $settings);
        self::assertSame('secure', $crawler->filter('[data-venue-door-card] input[name="door[preset]"][checked]')->attr('value'));
        self::assertSame('wait', $crawler->filter('[data-venue-door-card] input[name="door[signed_in]"][checked]')->attr('value'));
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
        // The switch on the event's own door: Most secure, but signed-in people pick their name or join
        $this->browser->request('POST', $eventDoor, ['_token' => 'csrf-token', 'door' => ['preset' => 'custom', 'who' => 'list', 'passcode' => 'everyone', 'account' => '1', 'signed_in' => 'pick']]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('pick', $this->browser->request('GET', $eventDoor)->filter('input[name="door[signed_in]"][checked]')->attr('value'));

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
        [$address, $wrong] = $this->ownAddress();
        $left = $wrong->consume(0)->getRemainingTokens();

        $this->keepCookie(OnlineVenueCookie::KEY_NAME, OnlineToken::generate());
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '']), server: ['REMOTE_ADDR' => $address]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($left - 1, $wrong->consume(0)->getRemainingTokens());

        // The last ones used up: even the current key waits, as after wrong passcodes
        $wrong->consume($left - 1);
        $this->keepCookie(OnlineVenueCookie::KEY_NAME, $this->doorKey());
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '']), server: ['REMOTE_ADDR' => $address]);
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

    public function testTheJoinLinkFollowsTheVenueDoor(): void
    {
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
        $token = $this->database->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => OnlineVenueScene::COMPETITION]);
        self::assertIsString($token);
        $join = '/en/join/' . $token;

        // Balanced: the form, as ever
        self::assertCount(1, $this->browser->request('GET', $join)->filter('form [name="name"]'));

        // Accounts only: a guest is asked to sign in - and refused when they post anyway
        OnlineVenueScene::door($this->messageBus, new VenueDoorPolicy(VenueDoorWho::Anyone, VenueDoorPasscode::Strangers, true, 60, true));
        $crawler = $this->browser->request('GET', $join);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-online-join-state="account_required"]'));
        self::assertSame('/login?return=' . $join, $crawler->filter('[data-online-join-sign-in]')->attr('href'));
        self::assertCount(0, $crawler->filter('form [name="name"]'));
        $this->browser->request('POST', $join, ['_token' => 'csrf-token', 'round' => OnlineVenueScene::SOLO, 'name' => 'Gina Guest', 'cf-turnstile-response' => TurnstileHttpMock::PASSING_JOIN_TOKEN]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->people('Gina Guest'));

        // ... the organiser's join-link row and card say why
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertStringContainsString('guests are asked to sign in', $this->browser->request('GET', '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/links')->filter('[data-join-link-door="door_account"]')->text());

        // Only my list: nobody joins by the link, and the organiser reads why on both
        OnlineVenueScene::door($this->messageBus, new VenueDoorPolicy(VenueDoorWho::ListOnly, VenueDoorPasscode::Strangers, true, 60, false));
        self::assertStringContainsString('lets only people on your list in', $this->browser->request('GET', '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/links')->filter('[data-join-link-door="door_list"]')->text());
        self::assertStringContainsString('lets only people on your list in', $this->browser->request('GET', '/en/online-rounds/' . OnlineVenueScene::SOLO . '/settings')->filter('[data-join-link-door="door_list"]')->text());
        $this->browser->getCookieJar()->clear();
        $crawler = $this->browser->request('GET', $join);
        self::assertCount(1, $crawler->filter('[data-online-join-state="list_only"]'));
        self::assertCount(0, $crawler->filter('[data-online-join-sign-in]'));
        // Signed in too
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::assertCount(1, $this->browser->request('GET', $join)->filter('[data-online-join-state="list_only"]'));
    }

    public function testAnArrayWhereTheKeyBelongsIsABadRequestNotAnError(): void
    {
        $this->browser->request('GET', '/play/' . OnlineVenueScene::SLUG . '?k[]=x', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseStatusCodeSame(400);
        $this->browser->request('GET', self::PAGE . '?k[]=x');
        self::assertResponseStatusCodeSame(400);

        // Array cookies are none of ours: the page as for anybody
        $this->browser->getCookieJar()->set(new Cookie(OnlineVenueCookie::KNOWN_NAME . '[]', 'x', null, self::PAGE, 'localhost', true, true));
        $this->browser->getCookieJar()->set(new Cookie(OnlineVenueCookie::KEY_NAME . '[]', 'x', null, self::PAGE, 'localhost', true, true));
        $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
    }

    public function testANameThatAlreadyWaitsIsNoSecondRequest(): void
    {
        $count = "SELECT COUNT(*)::text FROM online_check_in_request WHERE typed_name = 'Quinn Newcomer'";
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Quinn Newcomer']));
        self::assertResponseStatusCodeSame(303);
        $wait = $this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE);
        self::assertNotNull($wait);
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());

        // The same browser sends the form again (another tab, Back): to its waiting page by a GET, never a 200 to the POST
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Quinn Newcomer']));
        self::assertResponseRedirects(self::PAGE, 303);
        self::assertCount(1, $this->browser->followRedirect()->filter('[data-venue-state="waiting"]'));
        self::assertSame('1', $this->database->fetchOne($count));

        // Another browser, the same name: refused at the name, no request, nothing of the first one's
        $this->browser->getCookieJar()->clear();
        $crawler = $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Newcomer Quinn']));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('already waiting for the organiser', $crawler->filter('#venue-name-error')->text());
        self::assertNull($this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE));
        self::assertSame('1', $this->database->fetchOne($count));
        self::assertSame('0', $this->database->fetchOne("SELECT COUNT(*)::text FROM online_check_in_request WHERE typed_name = 'Newcomer Quinn'"));
    }

    public function testAWaitingGuestWhoseRequestEndedWithoutAnAnswerIsToldSo(): void
    {
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Quinn Newcomer']));
        self::assertResponseStatusCodeSame(303);
        $wait = $this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE);
        self::assertNotNull($wait);

        // No host took it up for a while; another browser asks for the name and takes its place
        $this->database->executeStatement(
            'UPDATE online_check_in_request SET created_at = ' . TestClock::SQL_NOW . " - make_interval(secs => :held) WHERE typed_name = 'Quinn Newcomer'",
            ['held' => CheckInToVenueHandler::NAME_HELD_FOR_SECONDS],
        );
        $this->browser->getCookieJar()->clear();
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Quinn Newcomer']));
        self::assertResponseStatusCodeSame(303);
        self::assertSame('1', $this->database->fetchOne("SELECT COUNT(*)::text FROM online_check_in_request WHERE typed_name = 'Quinn Newcomer' AND status = 'withdrawn'"));

        // The first browser: the form again, with a word on why - never a bare form
        $this->browser->getCookieJar()->clear();
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-venue-state="waiting"]'));
        self::assertStringContainsString('Your request ended before an organiser answered. Ask again below.', $crawler->filter('[data-venue-notice]')->text());
        self::assertCount(1, $crawler->filter('input[name="name"]'));

        // Said once: the used-up secret goes with that page
        self::assertCount(0, $this->browser->request('GET', self::PAGE)->filter('[data-venue-notice]'));
    }

    public function testAGuestWaitingAtADoorNowForAccountsIsToldToSignIn(): void
    {
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Quinn Newcomer']));
        self::assertResponseStatusCodeSame(303);
        $wait = $this->responseCookie(OnlineVenueCookie::WAIT_NAME, self::PAGE);
        self::assertNotNull($wait);
        $this->keepCookie(OnlineVenueCookie::WAIT_NAME, (string) $wait->getValue());
        self::assertCount(1, $this->browser->request('GET', self::PAGE)->filter('[data-venue-state="waiting"]'));

        $status = self::PAGE . '/status';
        $this->browser->request('GET', $status);
        self::assertSame(['status' => 'pending'], json_decode((string) $this->browser->getResponse()->getContent(), true));

        // The team switches to accounts only: no host could let the guest in any more - the open waiting page's poll
        // sends it to the page again, which says so
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostSecure());
        $this->browser->request('GET', $status);
        self::assertSame(['status' => 'answered'], json_decode((string) $this->browser->getResponse()->getContent(), true));
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-venue-state="waiting"]'));
        self::assertStringContainsString('now needs a MySpeedPuzzling account', $crawler->filter('[data-venue-notice]')->text());
        self::assertCount(1, $crawler->filter('[data-venue-sign-in]'));
        self::assertSame('withdrawn', $this->database->fetchOne("SELECT status FROM online_check_in_request WHERE typed_name = 'Quinn Newcomer'"));
    }

    public function testAKnownGuestHasNoWayBackAtADoorForAccounts(): void
    {
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous']));
        self::assertResponseStatusCodeSame(303);
        $known = $this->responseCookie(OnlineVenueCookie::NAME, self::PAGE);
        self::assertNotNull($known);
        $this->keepCookie(OnlineVenueCookie::NAME, (string) $known->getValue());
        self::assertCount(1, $this->browser->request('GET', self::PAGE)->filter('[data-venue-state="welcome_back"]'));

        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostSecure());
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(0, $crawler->filter('[data-venue-state="welcome_back"]'));
        self::assertCount(1, $crawler->filter('[data-venue-sign-in-first]'));
    }

    public function testAnotherVenuesRememberedDeviceIsNobodyHere(): void
    {
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous']));
        $checkInId = $this->database->fetchOne("SELECT id FROM online_check_in_request WHERE typed_name = 'Arthur Anonymous'");
        self::assertIsString($checkInId);

        // The same check-in, signed for another venue
        $response = new Response();
        self::getContainer()->get(OnlineVenueCookie::class)->rememberKnown($response, OnlineVenueScene::SLUG, Uuid::uuid7()->toString(), $checkInId, TestClock::now()->getTimestamp() - 60);
        $other = array_values(array_filter($response->headers->getCookies(), static fn (ResponseCookie $one): bool => $one->getName() === OnlineVenueCookie::KNOWN_NAME))[0];
        $this->browser->getCookieJar()->clear();
        $this->keepCookie(OnlineVenueCookie::KNOWN_NAME, (string) $other->getValue());

        self::assertCount(0, $this->browser->request('GET', self::PAGE)->filter('[data-venue-remembered]'));
    }

    public function testNoEventPickedAtADoorWithoutAPasscodeAsksForTheEventAndCountsNothing(): void
    {
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostConvenient());
        [$address, $wrong] = $this->ownAddress();
        $left = $wrong->consume(0)->getRemainingTokens();

        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Rowan Newcomer', 'passcode' => '', 'event' => Uuid::uuid7()->toString()]), server: ['REMOTE_ADDR' => $address]);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-venue-error="event"]'));
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-venue-error="passcode"]'));
        self::assertSame($left, $wrong->consume(0)->getRemainingTokens());
    }

    public function testAClosedVenueReadsTheSameForTheRightKeyAndAWrongOne(): void
    {
        $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, false));
        $answers = [];

        foreach ([$this->doorKey(), OnlineToken::generate()] as $key) {
            $this->browser->getCookieJar()->clear();
            $this->keepCookie(OnlineVenueCookie::KEY_NAME, $key);
            $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Arthur Anonymous', 'passcode' => '']));
            self::assertResponseStatusCodeSame(422);
            $answers[] = $this->browser->getCrawler()->filter('[data-venue-error]')->each(static fn (Crawler $error): string => $error->text());
            self::assertNull($this->responseCookie(OnlineVenueCookie::KEY_NAME, self::PAGE), 'no cookie told apart');
        }

        self::assertNotSame([], $answers[0]);
        self::assertSame($answers[0], $answers[1]);
    }

    public function testAnEventDoorSentWithoutAPresetIsWhatItsSwitchesSay(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('POST', '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/door', ['_token' => 'csrf-token', 'door' => ['who' => 'list', 'passcode' => 'everyone', 'account' => '1']]);
        self::assertResponseStatusCodeSame(303);

        $stored = $this->database->fetchOne('SELECT online_door FROM competition WHERE id = :id', ['id' => OnlineVenueScene::COMPETITION]);
        self::assertIsString($stored);
        self::assertTrue(VenueDoorPolicy::fromArray((array) json_decode($stored, true))->equals(new VenueDoorPolicy(VenueDoorWho::ListOnly, VenueDoorPasscode::Everyone, false, 0, true)), 'never a silent Balanced');
    }

    /**
     * @return iterable<string, array{VenueDoorPolicy}>
     */
    public static function presets(): iterable
    {
        yield 'most secure' => [VenueDoorPolicy::mostSecure()];
        yield 'balanced' => [VenueDoorPolicy::balanced()];
        yield 'most convenient' => [VenueDoorPolicy::mostConvenient()];
        yield 'custom: anybody with the passcode' => [OnlineVenueScene::anyoneWithThePasscode()];
    }

    /**
     * The door's guarantees a guest can test from the outside, under every door: no guest sees the list's names, the
     * robot check stays, a wrong passcode reads exactly like a closed venue, a wrong QR key counts like a wrong passcode,
     * and watching makes nobody a participant (the rest: OnlineVenueDoorTest's data provider)
     */
    #[DataProvider('presets')]
    public function testAGuestFindsTheSameGuaranteesUnderEveryDoor(VenueDoorPolicy $door): void
    {
        OnlineVenueScene::door($this->messageBus, $door);
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));

        $page = (string) $this->browser->request('GET', self::PAGE)->html();
        foreach (['Arthur Anonymous', 'Nora Notoken', 'Olivia Online'] as $name) {
            self::assertStringNotContainsString($name, $page);
        }

        if ($door->takesGuests()) {
            $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Quinn Newcomer', 'cf-turnstile-response' => '']));
            self::assertResponseStatusCodeSame(422);
            self::assertCount(1, $this->browser->getCrawler()->filter('[data-venue-error="form"]'));
            self::assertSame(0, $this->checkIns());
        }

        [$address, $wrong] = $this->ownAddress();
        $left = $wrong->consume(0)->getRemainingTokens();
        $this->keepCookie(OnlineVenueCookie::KEY_NAME, OnlineToken::generate());
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Quinn Newcomer', 'passcode' => 'wrong']), server: ['REMOTE_ADDR' => $address]);
        $wrongPasscode = $this->browser->getCrawler()->filter('[data-venue-error]')->each(static fn (Crawler $error): string => $error->text());
        if ($door->passcode !== VenueDoorPasscode::Nobody) {
            self::assertResponseStatusCodeSame(422);
            self::assertSame($left - 1, $wrong->consume(0)->getRemainingTokens(), 'a wrong key and a wrong passcode: one try');
        }

        $this->browser->getCookieJar()->clear();
        $this->database->executeStatement('DELETE FROM online_check_in_request');
        $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, false));
        $this->browser->request('POST', self::PAGE, $this->fields(['name' => 'Quinn Newcomer']));
        self::assertResponseStatusCodeSame(422);
        if ($door->passcode !== VenueDoorPasscode::Nobody) {
            self::assertSame($wrongPasscode, $this->browser->getCrawler()->filter('[data-venue-error]')->each(static fn (Crawler $error): string => $error->text()));
        }
        self::assertSame(0, $this->checkIns());

        // Most convenient let the new name in above, as it says; watching adds nobody
        $people = $this->people();
        // ("Watch the stage", venue-parts.md §3 "As built: S" - closed here, spectators are not allowed: 404)
        $this->browser->request('GET', '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/stage/watch');
        self::assertResponseStatusCodeSame(404);
        self::assertSame($people, $this->people());
    }

    /**
     * A client address of this test alone, and its bucket of wrong passcodes - the limiter's store is shared by every
     * test (and ParaTest worker) and outlives them (config/packages/test/rate_limiter.php)
     *
     * @return array{string, \Symfony\Component\RateLimiter\LimiterInterface}
     */
    private function ownAddress(): array
    {
        $address = sprintf('2001:db8:%x:%x::1', random_int(1, 0xFFFF), random_int(1, 0xFFFF));

        return [$address, self::getContainer()->get('limiter.online_venue_wrong')->create(OnlineVenueAttempts::addressOf($address))];
    }

    private function people(null|string $name = null): int
    {
        $count = $name === null
            ? $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = :id', ['id' => OnlineVenueScene::COMPETITION])
            : $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE name = :name', ['name' => $name]);
        self::assertTrue(is_int($count) || is_string($count));

        return (int) $count;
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
