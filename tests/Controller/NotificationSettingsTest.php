<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Controller\Native\RegisterPushDeviceController;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Notification settings (docs/features/notifications.md "Settings", 2026-12-12): one page for the bell, this phone and
 * e-mails, one look per platform, every switch saving as it is flipped - the same messages as before (the bell's and the
 * e-mail switches = EditMessagingSettings, the push categories = EditPushSettings).
 */
final class NotificationSettingsTest extends WebTestCase
{
    private const string URL = '/en/notification-settings';
    private const string IOS_PUSH = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button top-bar nav-badges push]';
    private const string ANDROID_PUSH = 'Mozilla/5.0 (Linux; Android 15) MySpeedPuzzling Android/1.1.0; Hotwire Native Android; Turbo Native Android; bridge-components: [button top-bar nav-badges push]';
    private const string IOS_OLD = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [social-sign-in]';
    private const string BROWSER = 'Mozilla/5.0 (Macintosh) AppleWebKit/605.1.15 Safari/605.1.15';

    private function signedIn(string $userAgent = self::BROWSER, string $playerId = PlayerFixture::PLAYER_REGULAR): KernelBrowser
    {
        $browser = self::createClient();
        $browser->setServerParameter('HTTP_USER_AGENT', $userAgent);
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    public function testAGuestIsSentToSignIn(): void
    {
        $browser = self::createClient();
        $browser->request('GET', self::URL);
        self::assertResponseRedirects();
    }

    public function testTheThreeChannelsInPlainWordsOnTheWeb(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();

        self::assertSame('Notification settings', $crawler->filter('h1')->text());
        self::assertCount(1, $crawler->filter('.ns.ns-web'));
        self::assertCount(1, $crawler->filter('body.ns-body-web'));
        self::assertSame(
            ['In the app', 'On your phone', 'E-mail'],
            $crawler->filter('h2.ns-section-title')->each(static fn (Crawler $node): string => $node->text()),
        );
        // The bell is always on - said, not switchable
        self::assertStringContainsString('Always on', $crawler->filter('[data-testid="ns-bell-always-on"]')->text());
        self::assertCount(1, $crawler->filter('form[name="notification_settings_in_app"] [name="notification_settings_in_app[notifyFaster]"][role="switch"]'));
        self::assertCount(1, $crawler->filter('form[name="notification_settings_email"] [name="notification_settings_email[importEmails]"]'));
        self::assertCount(1, $crawler->filter('#feature-request-emails'), 'the feature request list links here');
        // The web: what phone notifications are and where they are switched on - no state row, no switches without a phone
        self::assertStringContainsString('turn them on in the app', $crawler->filter('[data-testid="push-web-note"]')->text());
        self::assertCount(0, $crawler->filter('[data-controller~="native-push"][data-native-push-mode-value="settings"]'));
        self::assertCount(0, $crawler->filter('[data-testid="push-settings-form"]'));
        self::assertCount(0, $crawler->filter('[data-testid="push-phones"]'));
        // Every form saves as it is flipped
        self::assertCount(2, $crawler->filter('form[data-controller="settings-autosave"]'));
    }

    public function testTheAppsGetTheirOwnLookAndThePhonesStateRow(): void
    {
        foreach (['ios' => self::IOS_PUSH, 'android' => self::ANDROID_PUSH] as $platform => $userAgent) {
            $browser = $this->signedIn($userAgent);
            $crawler = $browser->request('GET', self::URL);
            self::assertResponseIsSuccessful();

            self::assertCount(1, $crawler->filter('.ns.ns-' . $platform), $platform);
            self::assertCount(1, $crawler->filter('body.ns-body-' . $platform), $platform);
            self::assertSame('On this phone', $crawler->filter('#ns-phone')->text());

            // A phone the server does not know yet: its room kept, nothing shown until the shell answers
            $state = $crawler->filter('[data-testid="push-state"][data-native-push-mode-value="settings"]');
            self::assertCount(1, $state, $platform);
            self::assertStringContainsString('is-pending', (string) $state->attr('class'));
            self::assertStringContainsString('is-muted', (string) $state->attr('class'));
            self::assertCount(1, $crawler->filter('[data-testid="push-turn-on"][data-action="native-push#enable"]:not([hidden])'));
            self::assertCount(1, $crawler->filter('[data-testid="push-open-settings"][data-action="native-push#openSettings"][hidden]'));
            // Fredrik's sentence: phone notifications off, the bell still has everything
            self::assertStringContainsString("Phone notifications are off. You'll still see everything in the bell, with the count on it.", $state->text());
            // Greyed while not allowed - never disabled (a disabled checkbox is missing from the POST = saved as off)
            self::assertCount(0, $crawler->filter('[data-testid="push-settings-form"] input[disabled]'));
            self::assertGreaterThan(0, $crawler->filter('[data-testid="push-settings-form"] input[type="checkbox"]')->count());
            self::assertCount(1, $crawler->filter('[data-testid="push-phones"]'));
            self::assertCount(3, $crawler->filter('form[data-controller="settings-autosave"]'));
            // The notifications page's offer is never here, and the layout's sync stands down for the state row
            self::assertCount(0, $crawler->filter('[data-testid="push-card"]'));
            self::ensureKernelShutdown();
        }
    }

    public function testAPhoneTheServerKnowsStartsAsAllowed(): void
    {
        $browser = $this->signedIn(self::IOS_PUSH);
        $token = self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken(RegisterPushDeviceController::CSRF_TOKEN_ID)->getValue();
        $browser->request('POST', '/native/push/register', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $token,
            'HTTP_ORIGIN' => 'http://localhost',
        ], content: (string) json_encode([
            'installationId' => '6f1c2a5e-8d3b-4c7a-9e21-0b5d4f3a2c11',
            'token' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90',
            'environment' => 'sandbox',
            'appVersion' => '1.1.0',
        ]));
        self::assertResponseIsSuccessful();

        $crawler = $browser->request('GET', self::URL);
        $state = $crawler->filter('[data-testid="push-state"]');
        self::assertStringNotContainsString('is-pending', (string) $state->attr('class'));
        self::assertStringNotContainsString('is-muted', (string) $state->attr('class'));
        self::assertCount(1, $crawler->filter('[data-native-push-target="grantedValue"]:not([hidden])'));
        self::assertCount(1, $crawler->filter('[data-testid="push-turn-on"][hidden]'));
        self::assertCount(1, $crawler->filter('[data-testid="push-phone"]'));
    }

    public function testAnAppBuiltBeforePushIsAskedToUpdate(): void
    {
        $crawler = $this->signedIn(self::IOS_OLD)->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="push-update-app"]'));
        self::assertCount(0, $crawler->filter('[data-controller~="native-push"][data-native-push-mode-value="settings"]'));
    }

    public function testTheBellsSwitchesSaveAsTheyAreFlippedAndTouchNothingElse(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::URL);
        $form = $crawler->filter('form[name="notification_settings_in_app"]')->form();
        $faster = $form['notification_settings_in_app[notifyFaster]'];
        self::assertInstanceOf(ChoiceFormField::class, $faster);
        self::assertSame('1', $faster->getValue(), 'on by default');
        $faster->untick();

        // The autosave request: JSON, no redirect, no flash
        $browser->request('POST', self::URL, $form->getPhpValues(), server: ['HTTP_X_SETTINGS_AUTOSAVE' => '1', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame('{"saved":true}', (string) $browser->getResponse()->getContent());

        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($player->allowDirectMessages, 'Edit profile\'s switch, untouched');
        self::assertTrue($player->resultEmailsEnabled, 'an e-mail switch, untouched');
        self::assertTrue($player->newsletterEnabled);

        $crawler = $browser->request('GET', self::URL);
        self::assertCount(0, $crawler->filter('[name="notification_settings_in_app[notifyFaster]"][checked]'));
        self::assertCount(0, $crawler->filter('.alert-success'), 'an autosave leaves no flash behind');
    }

    public function testWithoutTheScriptAFormStillSavesWithAFlash(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::URL);
        $form = $crawler->filter('form[name="notification_settings_email"]')->form();
        $newsletter = $form['notification_settings_email[newsletterEnabled]'];
        self::assertInstanceOf(ChoiceFormField::class, $newsletter);
        $newsletter->untick();
        $browser->submit($form);

        self::assertResponseRedirects(self::URL, 303);
        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->newsletterEnabled);
        self::assertTrue($player->allowDirectMessages);
        self::assertTrue($player->resultEmailsEnabled);
    }

    public function testAnExpiredFormIsRefusedWithoutSaving(): void
    {
        $browser = $this->signedIn();
        $browser->request('POST', self::URL, ['categories' => ['followed' => '1'], '_token' => 'expired'], server: ['HTTP_X_SETTINGS_AUTOSAVE' => '1']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('{"saved":false}', (string) $browser->getResponse()->getContent());
        self::assertFalse(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) > 0 FROM push_settings WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]));

        $crawler = $browser->request('GET', self::URL);
        $values = $crawler->filter('form[name="notification_settings_email"]')->form()->getPhpValues();
        self::assertIsArray($values['notification_settings_email']);
        unset($values['notification_settings_email']['newsletterEnabled']);
        $values['notification_settings_email']['_token'] = 'expired';
        $browser->request('POST', self::URL, $values, server: ['HTTP_X_SETTINGS_AUTOSAVE' => '1']);
        self::assertResponseStatusCodeSame(422);
        self::assertTrue(self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR)->newsletterEnabled);
    }

    public function testEditProfileSavesOnlyLetOthersMessageMe(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/edit-profile');
        $form = $crawler->filter('form[name="messaging_settings_form"]')->form();
        $field = $form['messaging_settings_form[allowDirectMessages]'];
        self::assertInstanceOf(ChoiceFormField::class, $field);
        $field->untick();
        $browser->submit($form);
        self::assertResponseRedirects();

        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->allowDirectMessages);
        self::assertTrue($player->resultEmailsEnabled);
        self::assertTrue($player->newsletterEnabled);
        self::assertTrue($player->importEmails);
    }
}
