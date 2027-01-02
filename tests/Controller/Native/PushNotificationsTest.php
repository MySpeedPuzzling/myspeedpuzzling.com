<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Controller\Native\RegisterPushDeviceController;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushInstallationCookie;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * The website side of push notifications (docs/features/mobile-apps/push-notifications.md): registering a phone, signing
 * out, the switches page and the "Get notified on this device" card.
 */
final class PushNotificationsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string IOS_UA = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [social-sign-in push]';
    private const string IOS_UA_WITHOUT_PUSH = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [social-sign-in]';
    private const string ANDROID_UA = 'Mozilla/5.0 (Linux; Android 15) MySpeedPuzzling Android/1.1.0; Hotwire Native Android; Turbo Native Android; bridge-components: [social-sign-in push]';
    private const string BROWSER_UA = 'Mozilla/5.0 (Macintosh) AppleWebKit/605.1.15 Safari/605.1.15';

    private const string IOS_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';
    private const string INSTALLATION = '6f1c2a5e-8d3b-4c7a-9e21-0b5d4f3a2c11';
    private const string OTHER_INSTALLATION = '6f1c2a5e-8d3b-4c7a-9e21-0b5d4f3a2c12';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    private function signedInApp(string $userAgent = self::IOS_UA, string $playerId = PlayerFixture::PLAYER_REGULAR): KernelBrowser
    {
        $browser = self::createClient();
        $browser->setServerParameter('HTTP_USER_AGENT', $userAgent);
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function register(KernelBrowser $browser, array $body, null|string $csrfToken = null): void
    {
        $token = $csrfToken ?? self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken(RegisterPushDeviceController::CSRF_TOKEN_ID)->getValue();

        $browser->request('POST', '/native/push/register', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $token,
            'HTTP_ORIGIN' => 'http://localhost',
        ], content: (string) json_encode($body));
    }

    /**
     * @return array<string, mixed>
     */
    private static function iosDevice(string $token = self::IOS_TOKEN, string $installation = self::INSTALLATION): array
    {
        return [
            'installationId' => $installation,
            'token' => $token,
            'environment' => 'sandbox',
            'appVersion' => '1.1.0',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function devices(): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT player_id, installation_id, platform, token, environment, app_version FROM push_device ORDER BY created_at',
        );
    }

    public function testTheAppRegistersThisPhoneForTheSignedInPlayer(): void
    {
        $browser = $this->signedInApp();
        $this->register($browser, self::iosDevice());

        self::assertResponseIsSuccessful();
        self::assertSame([[
            'player_id' => PlayerFixture::PLAYER_REGULAR,
            'installation_id' => self::INSTALLATION,
            'platform' => 'ios',
            'token' => self::IOS_TOKEN,
            'environment' => 'sandbox',
            'app_version' => '1.1.0',
        ]], $this->devices());

        $cookie = $browser->getCookieJar()->get(PushInstallationCookie::NAME);
        self::assertNotNull($cookie);
        self::assertSame(self::INSTALLATION, $cookie->getValue());
        self::assertTrue($cookie->isHttpOnly());

        // A rotated token replaces the old one on the same installation - one row per phone
        $newToken = str_repeat('f', 64);
        $this->register($browser, self::iosDevice($newToken));
        self::assertResponseIsSuccessful();
        self::assertSame([$newToken], array_column($this->devices(), 'token'));

        // The app was updated: the number on the icon starts with the version stored here (IconNumber)
        $this->register($browser, ['appVersion' => '1.4.0'] + self::iosDevice($newToken));
        self::assertResponseIsSuccessful();
        self::assertSame(['1.4.0'], array_column($this->devices(), 'app_version'));
    }

    public function testAnotherPlayerSigningInOnThePhoneTakesItOver(): void
    {
        $browser = $this->signedInApp();
        $this->register($browser, self::iosDevice());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->register($browser, self::iosDevice());

        self::assertSame([PlayerFixture::PLAYER_ADMIN], array_column($this->devices(), 'player_id'));
    }

    public function testATokenThatMovedToAnotherInstallationLeavesItsOldRow(): void
    {
        $browser = $this->signedInApp();
        $this->register($browser, self::iosDevice());
        // A restored backup: a new installation id, the same device token
        $this->register($browser, self::iosDevice(installation: '0a1b2c3d-1111-2222-3333-444455556666'));

        self::assertSame(['0a1b2c3d-1111-2222-3333-444455556666'], array_column($this->devices(), 'installation_id'));
    }

    public function testAndroidRegistersAnFcmToken(): void
    {
        $browser = $this->signedInApp(self::ANDROID_UA);
        $fcmToken = 'dXyZ123:APA91b' . str_repeat('Ab_-', 35);
        $this->register($browser, ['installationId' => self::INSTALLATION, 'token' => $fcmToken, 'environment' => 'production', 'appVersion' => '1.1.0']);

        self::assertResponseIsSuccessful();
        self::assertSame(['android'], array_column($this->devices(), 'platform'));

        // FCM has no sandbox
        $this->register($browser, ['installationId' => self::INSTALLATION, 'token' => $fcmToken, 'environment' => 'sandbox', 'appVersion' => '1.1.0']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testRegistrationIsRefusedOutsideTheAppsWithoutCsrfAndForMalformedDevices(): void
    {
        $browser = $this->signedInApp(self::BROWSER_UA);
        $this->register($browser, self::iosDevice());
        self::assertResponseStatusCodeSame(404);

        $browser->setServerParameter('HTTP_USER_AGENT', self::IOS_UA);
        $this->register($browser, self::iosDevice(), 'not-a-token');
        self::assertResponseStatusCodeSame(403);

        // An FCM token from the iOS app, a URL as installation id
        $this->register($browser, self::iosDevice('not-hex-at-all'));
        self::assertResponseStatusCodeSame(422);
        $this->register($browser, self::iosDevice(installation: 'https://example.com/x'));
        self::assertResponseStatusCodeSame(422);

        self::assertSame([], $this->devices());
    }

    public function testAGuestCannotRegister(): void
    {
        $browser = self::createClient();
        $browser->setServerParameter('HTTP_USER_AGENT', self::IOS_UA);
        $this->register($browser, self::iosDevice());

        self::assertNotSame(200, $browser->getResponse()->getStatusCode());
        self::assertSame([], $this->devices());
    }

    public function testSigningOutInTheAppStopsThisPhonesPushes(): void
    {
        $browser = $this->signedInApp();
        $this->register($browser, self::iosDevice());
        self::assertCount(1, $this->devices());

        $browser->request('GET', '/logout');

        self::assertSame([], $this->devices());
    }

    public function testThePageKnowsWhetherThisPhoneIsRegisteredForThePlayer(): void
    {
        $browser = $this->signedInApp();
        $crawler = $browser->request('GET', '/en/notifications');
        self::assertSame('false', $crawler->filter('[data-native-push-mode-value="sync"]')->attr('data-native-push-registered-value'));

        $this->register($browser, self::iosDevice());
        $crawler = $browser->request('GET', '/en/notifications');
        self::assertSame('true', $crawler->filter('[data-native-push-mode-value="sync"]')->attr('data-native-push-registered-value'));

        // Signed out and in again on the same phone: the row is gone, the page must register again
        $browser->request('GET', '/logout');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/notifications');
        self::assertSame('false', $crawler->filter('[data-native-push-mode-value="sync"]')->attr('data-native-push-registered-value'));
    }

    public function testSigningOutNeverRemovesAnotherPlayersPhone(): void
    {
        $browser = $this->signedInApp();
        $this->register($browser, self::iosDevice());

        // Another player signs in on this WebView without registering (an old cookie of the first player's installation)
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->getCookieJar()->set(new Cookie(PushInstallationCookie::NAME, self::INSTALLATION));
        $browser->request('GET', '/logout');

        self::assertSame([PlayerFixture::PLAYER_REGULAR], array_column($this->devices(), 'player_id'));
    }

    /**
     * The applause and comments categories show only while the player has not hidden the feature (docs/features/
     * home-feed/phase-4-comments.md "The opt-out rules"): while they are hidden, saving the page keeps what is stored
     * for them - a hidden switch is never read as "off", nor a stored "on" lost. "Faster" is no applause: always listed
     */
    public function testAHiddenCategoryKeepsItsStoredValue(): void
    {
        $browser = $this->signedInApp();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE player SET reactions_opted_out = true, comments_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $connection->executeStatement(
            'INSERT INTO push_settings (player_id, categories) VALUES (:id, CAST(:categories AS jsonb)) ON CONFLICT (player_id) DO UPDATE SET categories = EXCLUDED.categories',
            ['id' => PlayerFixture::PLAYER_REGULAR, 'categories' => '{"comments": true, "reactions": false}'],
        );

        $this->register($browser, self::iosDevice());
        $crawler = $browser->request('GET', '/en/notification-settings/puzzling');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#push-category-reactions'), 'Applause hidden - its switch is hidden.');
        self::assertCount(0, $crawler->filter('#push-category-comments'), 'Comments hidden - its switch is hidden.');
        self::assertCount(1, $crawler->filter('#push-category-stopwatch_running'));
        $browser->submit($crawler->filter('form[name="notification_topic"]')->form());
        self::assertResponseStatusCodeSame(303);

        $categories = $connection->fetchOne('SELECT categories FROM push_settings WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($categories);
        $saved = json_decode($categories, true);
        self::assertIsArray($saved);
        self::assertTrue($saved['comments']);
        self::assertFalse($saved['reactions']);
    }

    /**
     * "Questions about puzzles" (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications") is listed only while
     * puzzle Q&A is visible; while it is not, saving the page keeps the stored value
     */
    public function testTheQuestionsSwitchIsListedWhilePuzzleQaIsVisibleAndKeptWhileNot(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', false);
        $browser = $this->signedInApp();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            'INSERT INTO push_settings (player_id, categories) VALUES (:id, CAST(:categories AS jsonb)) ON CONFLICT (player_id) DO UPDATE SET categories = EXCLUDED.categories',
            ['id' => PlayerFixture::PLAYER_REGULAR, 'categories' => '{"questions": false}'],
        );

        $this->register($browser, self::iosDevice());
        $crawler = $browser->request('GET', '/en/notification-settings/puzzles');
        self::assertCount(0, $crawler->filter('#push-category-questions'), 'Puzzle Q&A hidden - its switch is hidden.');
        $browser->submit($crawler->filter('form[name="notification_topic"]')->form());
        self::assertResponseStatusCodeSame(303);
        $categories = $connection->fetchOne('SELECT categories FROM push_settings WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($categories);
        $saved = json_decode($categories, true);
        self::assertIsArray($saved);
        self::assertFalse($saved['questions'], 'a hidden switch is never read as "on" nor reset to its default');

        self::ensureKernelShutdown();
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $crawler = $this->signedInApp()->request('GET', '/en/notification-settings/puzzles');
        self::assertCount(1, $crawler->filter('#push-category-questions'));
        self::assertCount(0, $crawler->filter('#push-category-questions[checked]'), 'the stored "off"');
    }

    public function testATopicSavesItsPhoneSwitches(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $browser = $this->signedInApp();
        self::assertCount(0, $browser->request('GET', '/en/notification-settings/puzzlers')->filter('[name^="categories"]'), 'no phone, no switches of it');

        $this->register($browser, self::iosDevice());
        // Everything on but the followed players' times, "faster" and what waits for a yes (docs/features/quiet-notices.md)
        $on = [];

        foreach (['events', 'puzzling', 'puzzles', 'puzzlers'] as $topic) {
            $crawler = $browser->request('GET', '/en/notification-settings/' . $topic);
            self::assertResponseIsSuccessful();
            array_push($on, ...$crawler->filter('[name^="categories"][checked]')->extract(['name']));
            self::assertCount(0, $crawler->filter('[data-testid="push-card"]'), 'never the notifications page\'s offer');
        }

        self::assertCount(count(PushCategory::cases()) - 5, $on);
        self::assertNotContains('categories[followed]', $on);
        self::assertNotContains('categories[faster]', $on);
        self::assertNotContains('categories[wishlist_offers]', $on);
        self::assertNotContains('categories[month_ready]', $on);
        self::assertNotContains('categories[year_ago]', $on);

        $form = $crawler->filter('form[name="notification_topic"]')->form();
        $marketplace = $form['categories[marketplace]'];
        $followed = $form['categories[followed]'];
        self::assertInstanceOf(ChoiceFormField::class, $marketplace);
        self::assertInstanceOf(ChoiceFormField::class, $followed);
        $marketplace->untick();
        $followed->tick();
        $browser->submit($form);

        self::assertResponseStatusCodeSame(303);

        $categories = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT categories FROM push_settings WHERE player_id = :id',
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        self::assertIsString($categories);
        $saved = json_decode($categories, true);
        self::assertIsArray($saved);
        ksort($saved);
        self::assertSame(
            // Only the two that were changed: whoever left the others alone has not chosen anything about them
            ['followed' => true, 'marketplace' => false],
            $saved,
        );
    }

    /**
     * The script sends the whole form and names what was flipped. A page kept open since before a change on another phone
     * must not undo that change, and a kind it does not show or know is left alone. A choice missing from it is no error
     */
    public function testOneFlipChangesOneCategory(): void
    {
        $browser = $this->signedInApp();
        $database = self::getContainer()->get(Connection::class);
        $this->register($browser, self::iosDevice());
        $token = $browser->request('GET', '/en/notification-settings/puzzlers')->filter('[name="notification_topic[_token]"]')->attr('value');
        $database->executeStatement(
            'INSERT INTO push_settings (player_id, categories) VALUES (:player, :categories)',
            ['player' => PlayerFixture::PLAYER_REGULAR, 'categories' => '{"messages": false, "faster": true, "questions": false}'],
        );

        $browser->request('POST', '/en/notification-settings/puzzlers', [
            'notification_topic' => ['_token' => $token],
            'phone_shown' => '1',
            'categories' => ['messages' => '1', 'together' => '1'],
            // Not its own, and one nobody knows
            'changed' => ['categories[marketplace]', 'categories[events]', 'categories[nothing_we_know]'],
        ], server: ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_X_SETTINGS_AUTOSAVE' => '1']);

        self::assertResponseIsSuccessful();
        $categories = $database->fetchOne('SELECT categories FROM push_settings WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($categories);
        self::assertEquals(
            ['messages' => false, 'faster' => true, 'questions' => false, 'marketplace' => false],
            json_decode($categories, true),
        );
    }

    public function testThePlayerSeesTheirPhonesAndRemovesOne(): void
    {
        $browser = $this->signedInApp();
        $this->register($browser, self::iosDevice());

        $crawler = $browser->request('GET', '/en/notification-settings');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="push-phone"]'));
        self::assertStringContainsString('This device', $crawler->filter('[data-testid="push-phone"]')->text());

        // Somebody else's phone cannot be removed from here
        $other = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM push_device');
        self::assertIsString($other);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/en/notification-settings');
        self::assertCount(0, $crawler->filter('[data-testid="push-phone"]'));
        $this->register($browser, self::iosDevice(str_repeat('c', 64), self::OTHER_INSTALLATION));
        $token = $browser->request('GET', '/en/notification-settings')->filter('[data-testid="push-phone"] input[name="_token"]')->attr('value');
        $browser->request('POST', '/push-notifications/phones/' . $other . '/remove', ['_token' => $token]);
        self::assertCount(2, $this->devices());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/notification-settings');
        $browser->submit($crawler->filter('[data-testid="push-phone"] form')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertSame([PlayerFixture::PLAYER_ADMIN], array_column($this->devices(), 'player_id'));
    }

    public function testTheCardIsOfferedOnlyByAnAppThatCanPush(): void
    {
        $browser = $this->signedInApp();
        $crawler = $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        // Hidden until the shell answers `status`: shown only while undetermined and not dismissed here (the script)
        self::assertCount(1, $crawler->filter('[data-testid="push-card"][hidden][data-native-push-mode-value="card"]'));
        self::assertCount(1, $crawler->filter('[data-testid="push-card-not-now"][data-action="native-push#dismiss"]'));
        self::assertCount(1, $crawler->filter('[data-testid="push-card-turn-on"][data-action="native-push#enable"]'));
        // The layout keeps a rotated token fresh on every page (it stands down in the script where the card is)
        self::assertCount(1, $crawler->filter('[data-controller="native-push"][data-native-push-mode-value="sync"]'));

        $browser->setServerParameter('HTTP_USER_AGENT', self::IOS_UA_WITHOUT_PUSH);
        $crawler = $browser->request('GET', '/en/notifications');
        self::assertCount(0, $crawler->filter('[data-controller="native-push"]'));

        $browser->setServerParameter('HTTP_USER_AGENT', self::BROWSER_UA);
        $crawler = $browser->request('GET', '/en/notifications');
        self::assertCount(0, $crawler->filter('[data-controller="native-push"]'));
    }

    /**
     * Fredrik's case (Android tester 2026-12-12): no status banner on the notifications page, ever. A phone the server
     * knows gets no card at all (the layout's sync keeps it registered); the denied and granted states live on
     * Notification settings
     */
    public function testARegisteredPhoneGetsNoCardOnTheNotificationsPage(): void
    {
        $browser = $this->signedInApp();
        $this->register($browser, self::iosDevice());

        $crawler = $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="push-card"]'));
        self::assertCount(1, $crawler->filter('[data-native-push-mode-value="sync"]'));
        $html = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('Open device settings', $html);
        self::assertStringNotContainsString('turned off in your device settings', $html);
    }

    public function testSettingsLinkNotificationSettingsEverywhere(): void
    {
        foreach ([self::IOS_UA, self::BROWSER_UA] as $userAgent) {
            $browser = $this->signedInApp($userAgent);
            $crawler = $browser->request('GET', '/en/settings');
            self::assertResponseIsSuccessful();
            self::assertSame('/en/notification-settings', $crawler->filter('[data-testid="settings-open-notifications"]')->attr('href'));
            // Privacy has only "Messages from others", never the bell's and e-mail switches
            $crawler = $browser->request('GET', '/en/settings/privacy');
            self::assertCount(1, $crawler->filter('[name="messaging_settings_form[allowDirectMessages]"]'));
            self::assertCount(0, $crawler->filter('[name$="[resultEmailsEnabled]"]'));
            self::assertCount(0, $crawler->filter('[name$="[notifyFaster]"]'));
            self::ensureKernelShutdown();
        }
    }

    public function testTheOldAddressRedirectsToNotificationSettings(): void
    {
        $browser = $this->signedInApp();
        $browser->request('GET', '/en/push-notifications');
        self::assertResponseRedirects('/en/notification-settings', 301);

        $browser->request('GET', '/push-notifikace');
        self::assertResponseRedirects('/nastaveni-upozorneni', 301);

        // The query string goes along; a POST of a page still open keeps its method (307)
        $browser->request('GET', '/en/push-notifications?pushed=abc');
        self::assertResponseRedirects('/en/notification-settings?pushed=abc', 301);
        $browser->request('POST', '/en/push-notifications', ['categories' => ['followed' => '1']]);
        self::assertResponseRedirects('/en/notification-settings', 307);
    }
}
